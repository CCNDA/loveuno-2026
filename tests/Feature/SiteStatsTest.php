<?php

namespace Tests\Feature;

use App\Models\Profile;
use App\Models\User;
use App\Services\SiteStats;
use App\Support\Chart;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

// 愛諾園現況統計：前台只放數字、後台加說明與經營提醒（熊叔叔 2026-12-20；Asana 1221684498503589）
class SiteStatsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    private function member(string $gender, int $age = 35, array $user = [], array $profile = []): User
    {
        $u = User::factory()->create();
        $u->forceFill(array_merge(['last_login_at' => now()->subDays(3)], $user))->save();
        Profile::create(array_merge(['user_id' => $u->id, 'gender' => $gender, 'birth_year' => (int) date('Y') - $age], $profile));

        return $u;
    }

    private function gift(User $from, User $to, $on): void
    {
        DB::table('gifts')->insert(['sender_id' => $from->id, 'recipient_id' => $to->id, 'item' => 1, 'sent_on' => $on->toDateString(), 'created_at' => $on, 'updated_at' => $on]);
    }

    private function note(User $from, User $to, ?int $thread = null, int $daysAgo = 30): int
    {
        $at = now()->subDays($daysAgo);
        $id = DB::table('notes')->insertGetId(['sender_id' => $from->id, 'recipient_id' => $to->id, 'body' => '你好', 'created_at' => $at, 'updated_at' => $at]);
        DB::table('notes')->where('id', $id)->update(['thread_id' => $thread ?? $id]);

        return $id;
    }

    public function test_active_dating_members_exclude_deleted_suspended_dormant_and_community(): void
    {
        $this->member('男');
        $this->member('女', 40, ['legacy_status' => 2]);
        $this->member('女', 40, ['legacy_status' => null]);                  // 新版註冊：沒有舊站狀態也算
        $this->member('男', 35, ['legacy_status' => 4]);                     // 舊站社群會員不算
        $this->member('男', 35, ['last_login_at' => now()->subDays(400)]);  // 超過一年沒登入
        $this->member('女', 35, ['suspended_at' => now()]);                  // 停權
        $this->member('女', 35, ['deleted_at' => now()]);                    // 刪除
        $this->member('男', 35, ['is_admin' => true]);                       // 管理員（小布 12/20 第 2 點）
        $this->member('女', 35, ['is_demo' => true]);                        // 示範帳號
        $this->member('女', 35, ['legacy_id' => 1020171]);                  // 小芯測試帳號（網站測試員）

        $s = SiteStats::compute();
        $this->assertSame(['m' => 1, 'f' => 2, 'total' => 3], array_intersect_key($s['members'], ['m' => 0, 'f' => 0, 'total' => 0]));
        // 最近登入不限一年（交友會員、沒刪、沒停權）：3 天前的 3 人、400 天前的 1 人
        $this->assertSame(3, $s['logins']['d7']);
        $this->assertSame(3, $s['logins']['d365']);
    }

    public function test_reply_rates_by_who_started(): void
    {
        $m = $this->member('男');
        $f = $this->member('女');
        $f2 = $this->member('女');
        // 弟兄送禮，姊妹 3 天後回送；姊妹 2 送禮給弟兄，沒回
        $this->gift($m, $f, now()->subDays(60));
        $this->gift($f, $m, now()->subDays(57));
        $this->gift($f2, $m, now()->subDays(50));
        // 弟兄開話題、姊妹回覆；姊妹 2 開話題、沒人回
        $t = $this->note($m, $f);
        $this->note($f, $m, $t);
        $this->note($f2, $m);

        $s = SiteStats::compute();
        $this->assertSame(100.0, $s['gift_back']['m']['pct']);
        $this->assertSame(1.0, $s['gift_back']['m']['n']);
        $this->assertSame(2.0, $s['gift_back']['f']['people'], '姊妹送禮的有 2 人（各 1 份）');
        $this->assertSame(1.0, $s['note_reply']['f']['people']);
        $this->assertSame(0.0, $s['gift_back']['f']['pct'], '姊妹回送的那份之後弟兄沒再送；姊妹 2 也沒收到回禮');
        $this->assertSame(100.0, $s['note_reply']['m']['pct']);
        $this->assertSame(1.0, $s['note_reply']['f']['n'], '姊妹開的話題只有 1 個（她的回覆不是新話題）');
        $this->assertSame(0.0, $s['note_reply']['f']['pct'], '只算話題的第一張，姊妹的回覆不算她開的話題');
        $this->assertSame(['mf' => 1, 'fm' => 2], $s['gift_direction']);
        $this->assertSame(3, array_sum(array_column($s['yearly'], 'gifts')));
        $this->assertCount(5, $s['yearly'], '近 5 年（含今年）');
    }

    public function test_public_page_shows_numbers_only_and_hides_small_cells(): void
    {
        // 還沒算過：準備中，不是錯誤頁
        $this->get(route('stats'))->assertOk()->assertSee('統計資料準備中');

        foreach (range(1, 12) as $i) {
            $this->member('女', 32);
        }
        $this->member('男', 70);
        SiteStats::snapshot(true);   // 前台那份只有月底那次才寫

        $html = $this->get(route('stats'))->assertOk()->getContent();   // 沒登入也看得到
        $this->assertStringContainsString('愛諾園現況', $html);
        $this->assertMatchesRegularExpression('/<td>15<\/td>/', $html, '合計 13 人取到 5 的倍數寫 15');
        $this->assertStringNotContainsString('<td>13</td>', $html);
        $this->assertStringContainsString('少於 10', $html, '弟兄只有 1 人：不寫確切數字');
        $this->assertStringNotContainsString('<td>1</td>', $html);
        // 合計公開時，弟兄 1、姊妹 12 兩格都要遮（不然總數一減就知道弟兄是 1）；姊妹 12 不少於 10，寫「不公開」不寫「少於 10」（小鹿 12/20）
        $this->assertStringContainsString('<td>15</td><td>少於 10</td><td>不公開</td>', $html);
        // 前台不放解讀與後台才有的數字
        foreach (['經營提醒', '說明：', '前 10%', '擇偶年齡', '手機認證'] as $adminOnly) {
            $this->assertStringNotContainsString($adminOnly, $html, $adminOnly);
        }
        // 頁尾有入口
        $this->assertStringContainsString('href="' . route('stats') . '"', $this->get(route('about'))->getContent());
    }

    public function test_admin_page_has_explanations_and_reminders_and_is_admin_only(): void
    {
        foreach (range(1, 10) as $i) {
            $this->member($i % 2 ? '男' : '女', 40, ['phone_verified_at' => null]);   // 手機認證都沒有效
        }
        SiteStats::snapshot();

        $this->actingAs($this->member('女'))->get(route('admin.stats'))->assertForbidden();

        $admin = $this->member('男');
        $admin->forceFill(['is_admin' => true])->save();
        $html = $this->actingAs($admin)->get(route('admin.stats'))->assertOk()->getContent();
        $this->assertStringContainsString('經營提醒', $html);
        $this->assertStringContainsString('說明：', $html);
        $this->assertStringContainsString('請用公告或簡訊提醒會員重新認證', $html, '手機認證低於 6 成要提醒');
        // 後台總覽有入口
        $this->assertStringContainsString('href="' . route('admin.stats') . '"', $this->actingAs($admin)->get(route('admin.home'))->getContent());
    }

    public function test_reminders_follow_thresholds(): void
    {
        $base = [
            'members' => ['m' => 100, 'f' => 100, 'total' => 200, 'phone' => ['m' => 80, 'f' => 70], 'photo' => ['m' => 0, 'f' => 0], 'church' => ['m' => 0, 'f' => 0]],
            'age' => array_map(fn ($b) => ['band' => $b, 'm' => 20, 'f' => 20], SiteStats::AGE_BANDS),
            'gift_back' => ['m' => ['n' => 100, 'pct' => 20.0], 'f' => ['n' => 100, 'pct' => 22.0]],
            'top10' => ['m' => ['people' => 50, 'pct' => 30.0], 'f' => ['people' => 50, 'pct' => 30.0]],
            'got_gift' => ['m' => ['29 歲以下' => ['n' => 20, 'pct' => 60.0]]],
            'yearly' => [['year' => 2025, 'gifts' => 0, 'notes' => 0, 'senders' => 0], ['year' => 2026, 'gifts' => 0, 'notes' => 0, 'senders' => 0]],
        ];
        $this->assertSame([], SiteStats::reminders($base), '都在門檻內：沒有提醒');

        $bad = $base;
        $bad['members']['phone'] = ['m' => 45, 'f' => 36];
        $bad['age'][0] = ['band' => '29 歲以下', 'm' => 2, 'f' => 1];
        $bad['gift_back']['f']['pct'] = 30.0;
        $bad['top10']['f']['pct'] = 41.5;
        $bad['got_gift']['m']['29 歲以下'] = ['n' => 20, 'pct' => 26.0];
        $r = implode("\n", SiteStats::reminders($bad));
        foreach (['男生 45%、女生 36%', '29 歲以下的活躍交友會員只有 3 人', '女生主動送禮', '41.5%', '29 歲以下的男生'] as $want) {
            $this->assertStringContainsString($want, $r);
        }
    }

    public function test_cell_and_pct_hide_small_numbers(): void
    {
        $this->assertSame('少於 10', SiteStats::cell(0));
        $this->assertSame('少於 10', SiteStats::cell(9));
        $this->assertSame('10', SiteStats::cell(10));
        $this->assertSame('10', SiteStats::cell(12));
        $this->assertSame('15', SiteStats::cell(13));
        $this->assertSame('1,630', SiteStats::cell(1632));
        $this->assertSame('—', SiteStats::pct(70.0, 9));
        $this->assertSame('70%', SiteStats::pct(70.0, 10));
        $this->assertSame('25.3%', SiteStats::pct(25.3, 400));
    }

    public function test_groups_that_add_up_to_a_public_total_hide_a_second_cell(): void
    {
        // 只有一格少於 10：連最小的另一格一起遮，不然總數一減就知道
        $this->assertSame(['少於 10', SiteStats::SECONDARY, '300'], SiteStats::cells([3, 120, 300]));
        $this->assertSame(['m' => '少於 10', 'f' => '不公開'], SiteStats::cells(['m' => 1, 'f' => 12]));
        // 已經有兩格以上被遮、或都不用遮：照原樣
        $this->assertSame(['少於 10', '少於 10', '50'], SiteStats::cells([3, 4, 50]));
        $this->assertSame(['20', '1,630'], SiteStats::cells([20, 1632]));
        $this->assertSame(['少於 10'], SiteStats::cells([5]));
    }

    public function test_bar_chart_scales_bars_and_draws_nothing_for_hidden_cells(): void
    {
        $html = (string) Chart::bars('測試圖', ['甲', '乙', '丙'], [
            ['name' => '人數', 'color' => Chart::ONE, 'values' => [
                Chart::cell(200, '200'), Chart::cell(50, '50'), Chart::cell(3, '少於 10'),
            ]],
        ]);
        $this->assertStringContainsString('role="img" aria-label="測試圖（確切數字見下方表格）"', $html);
        $this->assertStringContainsString('--p:1;', $html, '最大的那條滿格');
        $this->assertStringContainsString('--p:0.25;', $html, '50／200');
        $this->assertSame(2, substr_count($html, 'class="hbar-bar"'), '被遮的格子不畫條（不然條長就洩漏數字）');
        $this->assertStringContainsString('title="丙：少於 10"', $html);
        $this->assertStringNotContainsString('chart-legend', $html, '一個系列不用圖例');

        $two = (string) Chart::bars('兩系列', ['甲'], [
            ['name' => '弟兄', 'color' => Chart::MEN, 'values' => [Chart::cell(40.0, '40%')]],
            ['name' => '姊妹', 'color' => Chart::WOMEN, 'values' => [Chart::cell(null, '—')]],
        ], 100);
        $this->assertStringContainsString('chart-legend', $two, '兩個系列要有圖例');
        $this->assertStringContainsString('--p:0.4;', $two, '比例圖固定以 100 為滿格');
        $this->assertStringContainsString('title="甲 姊妹：—"', $two);
        // 名稱會跳脫
        $this->assertStringContainsString('&lt;b&gt;', (string) Chart::bars('x', ['<b>'], [['name' => 'n', 'color' => Chart::ONE, 'values' => [Chart::cell(1, '1')]]]));
    }

    public function test_other_chart_kinds_hide_small_cells_too(): void
    {
        // 折線：被遮的年份不畫點、線斷開；只標最後一點
        $line = (string) Chart::line('折線', ['2024', '2025', '2026'], [['name' => '禮物', 'color' => Chart::VIOLET, 'values' => [
            Chart::cell(100, '100'), Chart::cell(5, '少於 10'), Chart::cell(50, '50'),
        ]]]);
        $this->assertSame(2, substr_count($line, 'class="lchart-dot"'));
        $this->assertStringNotContainsString('title="2025', $line);
        $this->assertSame(1, substr_count($line, 'class="lchart-lab"'));
        $this->assertStringContainsString('>50</span>', $line);
        $this->assertSame(0, substr_count($line, '<polyline'), '中間被遮，前後各只有一點：不畫線');

        // 人口金字塔：被遮的那邊不畫條
        $pyr = (string) Chart::pyramid('金字塔', ['30～39 歲'], ['name' => '弟兄', 'color' => Chart::MEN, 'values' => [Chart::cell(3, '少於 10')]], ['name' => '姊妹', 'color' => Chart::WOMEN, 'values' => [Chart::cell(40, '40')]]);
        $this->assertSame(1, substr_count($pyr, 'class="pyr-bar"'));

        // 圓餅：角度照人數（300：100 → 弟兄 0～270 度），每份之間 1 度白縫，圖例寫人數和百分比
        $pie = (string) Chart::pie('男女', [['name' => '弟兄', 'color' => Chart::MEN, 'v' => 300, 'text' => '300'], ['name' => '姊妹', 'color' => Chart::WOMEN, 'v' => 100, 'text' => '100']]);
        $this->assertStringContainsString('#257de0 1deg 270deg', $pie);
        $this->assertStringContainsString('#b5452f 271deg 360deg', $pie);
        $this->assertStringContainsString('姊妹 <b>100</b>（25%）', $pie);
        // 被遮、沒有數字的那份不畫扇形，只在圖例寫字
        $hidden = (string) Chart::pie('婚姻', [['name' => '未婚', 'color' => Chart::VIOLET, 'v' => 50, 'text' => '50'], ['name' => '人數少的幾項合併', 'color' => Chart::GRAY_LIGHT, 'v' => null, 'text' => '']]);
        $this->assertStringContainsString('#6a4ce2 0deg 360deg', $hidden);
        $this->assertStringNotContainsString('#cfc5be 0', $hidden);

        // 量表：以 100% 為滿格；沒有數字的不畫
        $m = (string) Chart::meters('比例', [['label' => '甲', 'color' => Chart::MEN] + Chart::cell(70.0, '70%'), ['label' => '乙', 'color' => Chart::WOMEN] + Chart::cell(null, '—')]);
        $this->assertStringContainsString('--p:0.7;', $m);
        $this->assertStringContainsString('--p:0;', $m);

        // 直條
        $c = (string) Chart::columns('登入', ['7 天內', '一年內'], [Chart::cell(5, '少於 10'), Chart::cell(80, '80')], Chart::ONE);
        $this->assertSame(1, substr_count($c, 'style="--p:'));
    }

    public function test_pages_show_charts_above_tables(): void
    {
        foreach (range(1, 12) as $i) {
            $this->member('女', 32, [], ['live_place' => '台北市']);
        }
        // 婚姻固定四類（小雙 12/22）：四類都要有 10 人以上才畫圓餅
        foreach (['未婚', '離婚', '喪偶'] as $mar) {
            foreach (range(1, 10) as $i) {
                $this->member('女', 32, [], ['live_place' => '台北市', 'marital' => $mar]);
            }
        }
        $this->member('男', 70, [], ['live_place' => '台北市']);
        SiteStats::snapshot(true);   // 前台那份只有月底那次才寫

        $html = $this->get(route('stats'))->assertOk()->getContent();
        $this->assertSame(4, substr_count($html, 'role="img"'), '年齡金字塔、地區橫條、婚姻圓餅、每年折線（弟兄少於 10：男女圓餅不畫；登入、回應只在後台）');
        $this->assertStringContainsString('class="stat-tiles"', $html);
        $this->assertLessThan(strpos($html, '<table', strpos($html, 'id="st-age"')), strpos($html, 'class="pyr"', strpos($html, 'id="st-age"')), '圖在表格上面');
        // 弟兄只有 1 人：年齡圖上 60 歲以上弟兄不畫條
        $this->assertStringContainsString('title="60 歲以上 弟兄：少於 10"><span class="pyr-val">少於 10</span></div>', $html);

        $admin = $this->member('男');
        $admin->forceFill(['is_admin' => true])->save();
        $this->assertSame(10, substr_count($this->actingAs($admin)->get(route('admin.stats'))->assertOk()->getContent(), 'role="img"'), '後台 10 張圖');
    }

    public function test_snapshot_is_scheduled_daily_after_sync(): void
    {
        $events = collect(app(Schedule::class)->events())->filter(fn ($e) => str_contains($e->command ?? '', 'stats:snapshot'));
        $this->assertCount(2, $events);
        [$public, $daily] = $events->partition(fn ($e) => str_contains($e->command, '--public'));
        $this->assertSame(['20 5 * * *'], $daily->pluck('expression')->values()->all());
        $this->assertSame(['50 23 ' . now()->daysInMonth . ' * *'], $public->pluck('expression')->values()->all(), '前台那份：每月最後一天 23:50');
    }

    public function test_chart_entrance_motion_is_gated_and_only_on_stats_pages(): void
    {
        // 熊叔叔 12/20 選「甲 CSS 進場動畫」：只在兩個統計頁載入
        $admin = $this->member('男');
        $admin->forceFill(['is_admin' => true])->save();
        SiteStats::snapshot(true);
        $this->get(route('stats'))->assertOk()->assertSee('js/chart-motion.js', false);
        $this->actingAs($admin)->get(route('admin.stats'))->assertOk()->assertSee('js/chart-motion.js', false);
        $this->get(route('home'))->assertDontSee('js/chart-motion.js', false);

        $css = file_get_contents(public_path('css/app.css'));
        $start = strpos($css, '/* 現況統計圖表進場動畫');
        $this->assertNotFalse($start);
        $block = substr($css, $start);
        // 每一條 animation 都包在 no-preference 裡、而且只掛在 .chart-go 底下（沒加 class 前是完整靜態圖）
        $open = '@media (prefers-reduced-motion: no-preference) {';
        $this->assertStringContainsString($open, $block);
        $inner = substr($block, strpos($block, $open) + strlen($open));
        $inner = substr($inner, 0, strpos($inner, "\n}\n"));
        $animLines = array_filter(explode("\n", $block), fn ($l) => str_contains($l, 'animation: chart-'));
        $this->assertGreaterThanOrEqual(10, count($animLines));
        foreach ($animLines as $l) {
            $this->assertStringContainsString($l, $inner, '動畫要在 no-preference 裡：' . $l);
            $this->assertMatchesRegularExpression('/^\s*\.chart-go /', $l);
        }
        $this->assertMatchesRegularExpression('/@media \(prefers-reduced-motion: reduce\) \{ \.chart-go, \.chart-go \* \{ animation: none !important; \} \}/', $block);
        // 時長＋最大延遲（錯開最多 12 個）≤ 1.3 秒
        preg_match_all('/animation: chart-[a-z-]+ ([.\d]+)s [^;]*?(?: ([.\d]+)s| calc\(([^;]+?)\))? both;/', $block, $m, PREG_SET_ORDER);
        $this->assertCount(count($animLines), $m);
        foreach ($m as $hit) {
            $delay = (float) ($hit[2] ?? 0);
            if (! empty($hit[3])) {
                preg_match('/(?:([.\d]+)s \+ )?var\(--([it]), [01]\) \* ([.\d]+)(ms|s)/', $hit[3], $c);
                $this->assertNotEmpty($c, $hit[0]);
                $max = $c[2] === 'i' ? 12 : 1;
                $delay = (float) ($c[1] ?: 0) + $max * (float) $c[3] / ($c[4] === 'ms' ? 1000 : 1);
            }
            $this->assertLessThanOrEqual(1.3, (float) $hit[1] + $delay, $hit[0]);
        }
        // 只動 transform／opacity／clip-path，顏色不寫死
        preg_match_all('/@keyframes chart-[a-z-]+ \{([^\n]+)\}/', $block, $k);
        $this->assertGreaterThanOrEqual(6, count($k[1]));
        foreach ($k[1] as $frames) {
            preg_match_all('/([a-z-]+):/', $frames, $props);
            $this->assertEmpty(array_diff($props[1], ['transform', 'opacity', 'clip-path']), $frames);
        }
        $this->assertDoesNotMatchRegularExpression('/#[0-9a-fA-F]{3,6}\b|rgba?\(/', $block);

        // JS：減少動態效果或沒有 IntersectionObserver 就什麼都不做；數字數完寫回原字
        $js = file_get_contents(public_path('js/chart-motion.js'));
        $this->assertMatchesRegularExpression("/if \\(reduce \\|\\| !\\('IntersectionObserver' in window\\)\\) \\{ return; \\}/", $js);
        $this->assertStringContainsString("chart.classList.add('chart-go')", $js);
        // 大數字列是真的文字、沒有 role=img，也要被看到才會數上來（12/20 錄影時發現漏掉）
        $this->assertStringContainsString("querySelectorAll('main [role=\"img\"], main .stat-tiles')", $js);
        $this->assertStringContainsString('el.textContent = orig', $js);
        $this->assertStringNotContainsString('innerHTML', $js);
    }

    public function test_reply_rates_skip_samples_still_inside_the_waiting_period(): void
    {
        // 小布 12/20 審查 A：還沒滿 30 天的禮物、還沒滿 14 天的話題，對方還來得及回，不能算「沒回」
        $m = $this->member('男');
        $f = $this->member('女');
        $this->gift($m, $f, now()->subDays(40));     // 滿 30 天、沒回 → 算
        $this->gift($m, $f, now()->subDays(29));     // 還在 30 天內 → 不算
        $this->gift($m, $f, now()->subDays(3));      // 不算
        $this->note($m, $f, null, 20);               // 滿 14 天、沒回 → 算
        $this->note($m, $f, null, 13);               // 不算
        $this->note($m, $f, null, 1);                // 不算

        $s = SiteStats::compute();
        $this->assertSame(1.0, $s['gift_back']['m']['n']);
        $this->assertSame(0.0, $s['gift_back']['m']['pct']);
        $this->assertSame(1.0, $s['note_reply']['m']['n']);
    }

    // 小鹿 12/20 第二輪反例：某性別剛好 10 位各開一個話題、9 個有回 → 90%；下一份唯一沒回的那個回了 → 100%，
    // 知道其他 9 個的人就推得回那一位。比例（回覆、回禮）和最近登入都是個人行為，前台整個不放、公開檔也不存，只留後台。
    public function test_reply_rates_and_logins_are_not_public(): void
    {
        $men = [];
        foreach (range(1, 10) as $i) {
            $men[] = $this->member('男');
        }
        $f = $this->member('女');
        $threads = [];
        foreach ($men as $i => $m) {
            $threads[$i] = $this->note($m, $f);
            if ($i < 9) {
                $this->note($f, $m, $threads[$i], 29);
            }
        }
        SiteStats::snapshot(true);
        $this->assertEquals(90.0, SiteStats::latest()['note_reply']['m']['pct'], '後台照算');
        $a = $this->get(route('stats'))->assertOk()->getContent();

        $this->note($f, $men[9], $threads[9], 1);   // 唯一沒回的那個回了
        SiteStats::snapshot(true);
        $this->assertEquals(100.0, SiteStats::latest()['note_reply']['m']['pct']);
        $b = $this->get(route('stats'))->assertOk()->getContent();

        foreach ([$a, $b] as $html) {
            foreach (['meter-row', '紙條話題', '收到回覆', '回禮', '最近一次登入', '7 天內', '>90%<', '>100%<'] as $no) {   // 圓餅圖例的「（100%）」是婚姻只有一類，不是比例
                $this->assertStringNotContainsString($no, $html, '前台不放：' . $no);
            }
        }
        $this->assertSame($a, $b, '每天的排程不動公開頁，一個字都不變');
        $pub = SiteStats::latestPublic();
        $this->assertSame(SiteStats::PUBLIC_KEYS, array_keys($pub), '公開檔只存公開欄位');
        foreach (['note_reply', 'gift_back', 'logins', 'top10', 'got_gift'] as $k) {
            $this->assertArrayNotHasKey($k, $pub);
        }

        $admin = $this->member('男');
        $admin->forceFill(['is_admin' => true])->save();
        $this->actingAs($admin)->get(route('admin.stats'))->assertOk()->assertSee('100%');
    }

    public function test_age_columns_per_gender_also_hide_a_second_cell(): void
    {
        // 小布 12/20 第 1 點：每個性別那一欄也走 cells()（只有一格少於 10 時連最小的另一格一起遮）
        foreach (range(1, 12) as $i) {
            $this->member('男', 35);
        }
        foreach (range(1, 15) as $i) {
            $this->member('男', 45);
        }
        foreach (range(1, 11) as $i) {
            $this->member('男', 55);
        }
        foreach (range(1, 13) as $i) {
            $this->member('男', 65);
        }
        $this->member('男', 25);                    // 29 歲以下只有 1 人
        SiteStats::snapshot(true);

        $html = $this->get(route('stats'))->assertOk()->getContent();
        $table = substr($html, strpos($html, '<th scope="row">29 歲以下</th>'));
        $table = substr($table, 0, strpos($table, '</tbody>'));
        // 弟兄欄 1／12／15／11／13：只有 29 歲以下一格少於 10 → 其餘最小的 50～59 歲（11）也要遮，寫「不公開」不寫「少於 10」（小鹿 12/20）
        $this->assertStringContainsString('<tr><th scope="row">50～59 歲</th><td>不公開</td>', $table);
        $this->assertStringStartsWith('<th scope="row">29 歲以下</th><td>少於 10</td>', $table);
        // 其他取到 5 的倍數：12→10、15→15、13→15
        $this->assertStringContainsString('<tr><th scope="row">30～39 歲</th><td>10</td>', $table);
        $this->assertStringContainsString('<tr><th scope="row">40～49 歲</th><td>15</td>', $table);
        $this->assertStringContainsString('<tr><th scope="row">60 歲以上</th><td>15</td>', $table);
    }

    // 小鹿 12/20 反例一：只有一類 1 人。那格和次小的一格（未婚 20）都要遮，而且不能畫圓餅（合併那一份＝總數，等於把少數類別算回來）
    public function test_marital_with_a_hidden_category_draws_no_pie_and_secondary_is_not_called_small(): void
    {
        foreach (range(1, 20) as $i) {
            $this->member('女', 32, [], ['marital' => '未婚']);
        }
        foreach (range(1, 25) as $i) {
            $this->member('女', 32, [], ['marital' => '喪偶']);
        }
        foreach (range(1, 30) as $i) {
            $this->member('女', 32, [], ['marital' => '']);
        }
        $this->member('女', 32, [], ['marital' => '離婚']);
        SiteStats::snapshot(true);

        $html = $this->get(route('stats'))->assertOk()->getContent();
        $sec = substr($html, strpos($html, 'id="st-marital"'));
        $sec = substr($sec, 0, strpos($sec, '</section>'));
        $this->assertStringNotContainsString('pie-disc', $sec, '有被遮的類別：不畫圓餅');
        $this->assertStringNotContainsString('%', $sec, '不出比例');
        $this->assertStringContainsString('<th scope="row">未婚</th><td>不公開</td>', $sec, '20 人不能寫成「少於 10」');
        $this->assertStringContainsString('<th scope="row">離婚</th><td>少於 10</td>', $sec);
        $this->assertStringNotContainsString('20', strip_tags($sec));
        $this->assertStringNotContainsString('21', strip_tags($sec));
    }

    // 小雙 12/22：婚姻固定四類、固定順序；0 人的類別照列「少於 10」，已婚與不認得的舊值併進「其他或沒填」，不單獨成列
    public function test_marital_rows_are_fixed_categories_in_fixed_order(): void
    {
        foreach (range(1, 12) as $i) {
            $this->member('男', 40, [], ['marital' => '離婚']);
        }
        $this->member('男', 40, [], ['marital' => '已婚']);
        $this->member('男', 40, [], ['marital' => '分居中']);
        // 小布 12/22：舊資料尾端帶空白，PAD SPACE 定序下 = '喪偶' 會命中；回傳字面值才對得上 MARITALS。
        // 喪偶只放這一筆（同組有不帶空白的，回傳值可能剛好是乾淨的那筆、測不出來）；未婚留 0 人，測 0 人照列
        $this->member('男', 40, [], ['marital' => '喪偶 ']);
        SiteStats::snapshot(true);

        $s = SiteStats::latestPublic();
        $this->assertSame(['未婚', '離婚', '喪偶', '其他或沒填'], array_column($s['marital'], 'name'));
        $this->assertSame([0, 12, 1, 2], array_column($s['marital'], 'n'));

        $html = $this->get(route('stats'))->assertOk()->getContent();
        $sec = substr($html, strpos($html, 'id="st-marital"'));
        $sec = substr($sec, 0, strpos($sec, '</section>'));
        preg_match_all('#<th scope="row">([^<]+)</th>#u', $sec, $m);
        $this->assertSame(['未婚', '離婚', '喪偶', '其他或沒填'], $m[1], '固定順序、不依人數排');
        $this->assertStringContainsString('<th scope="row">未婚</th><td>少於 10</td>', $sec, '0 人也照列');
        $this->assertStringNotContainsString('已婚', $sec);
        $this->assertStringNotContainsString('分居中', $sec);
    }

    // 小布 12/22：後台圓餅一定拿到固定四類，全部 0 人時不能除以零、不能出 NaN
    public function test_pie_with_all_zero_parts_draws_empty_disc(): void
    {
        $html = (string) Chart::pie('婚姻', array_map(fn ($k) => ['name' => $k, 'color' => '#999', 'v' => 0, 'text' => '0'], SiteStats::MARITALS));
        $this->assertStringContainsString('conic-gradient(var(--line) 0deg 360deg)', $html);
        $this->assertStringNotContainsString('NaN', $html);
        $this->assertStringNotContainsString('INF', $html);
        $this->assertStringNotContainsString('%', $html);
    }

    // 小鹿 12/20：圖的長度、角度只能從顯示出來的字算，不能用原始數字（不然條長洩漏被取整、被遮的數）
    public function test_chart_geometry_uses_shown_text_not_raw_numbers(): void
    {
        $this->assertSame(['v' => 15.0, 'text' => '15'], Chart::cell(13, '15'));
        $this->assertSame(['v' => null, 'text' => '不公開'], Chart::cell(20, '不公開'));
        $this->assertSame(['v' => 1630.0, 'text' => '1,630'], Chart::cell(1632, '1,630'));
        $this->assertSame(['v' => 25.3, 'text' => '25.3%'], Chart::cell(25.3, '25.3%'));
        $pie = (string) Chart::pie('男女', [['name' => '弟兄', 'color' => Chart::MEN] + Chart::cell(13, '15'), ['name' => '姊妹', 'color' => Chart::WOMEN] + Chart::cell(47, '45')]);
        $this->assertStringContainsString('弟兄 <b>15</b>（25%）', $pie, '15／60，不是 13／60');
    }

    // 小鹿 12/20 第二輪：每天的快照相鄰兩份只差一人時，跨過取整邊界就看得出那一人，所以前台不能每天換。
    // 熊叔叔 2027-01-01：每月最後一天更新一次 → 只有 --public 那次換；每天 05:20（含月底當天、跨月第一天）只更新後台
    public function test_public_numbers_change_only_on_the_month_end_run(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 31)->setTime(23, 50));
        foreach (range(1, 22) as $i) {
            $this->member('女', 32);
        }
        $this->artisan('stats:snapshot --public')->assertSuccessful();
        $a = $this->get(route('stats'))->assertOk()->getContent();
        $this->assertStringContainsString('<td>20</td>', $a);
        $this->assertStringContainsString('每月最後一天更新，這次是 2026/12/31', $a);

        $this->member('女', 32);    // 23 人：取整會跳到 25
        $file = SiteStats::latestPublic();
        foreach ([[2027, 1, 1], [2027, 1, 2], [2027, 1, 31]] as [$y, $m, $d]) {
            $this->travelTo(now()->setDate($y, $m, $d)->setTime(5, 20));
            $this->artisan('stats:snapshot')->assertSuccessful();
            $this->assertSame(23, SiteStats::latest()['members']['total'], '後台每天照算');
            $this->assertSame($file, SiteStats::latestPublic(), "$y/$m/$d 05:20 前台不換");
        }

        $this->travelTo(now()->setDate(2027, 1, 31)->setTime(23, 50));
        $this->artisan('stats:snapshot --public')->assertSuccessful();
        $c = $this->get(route('stats'))->assertOk()->getContent();
        $this->assertStringContainsString('<td>25</td>', $c, '月底那次才換成新的');
        $this->assertStringContainsString('每月最後一天更新，這次是 2027/1/31', $c);
    }

    // 小鹿 1/1 審 0.51.10 第 1 項：前台檔不見或壞掉，月中也不可以拿當天的數字頂上
    public function test_missing_or_broken_public_file_never_gets_mid_month_numbers(): void
    {
        foreach (range(1, 22) as $i) {
            $this->member('女', 32);
        }
        $this->travelTo(now()->setDate(2027, 1, 15)->setTime(5, 20));
        $this->artisan('stats:snapshot')->assertFailed();      // 沒有月底的數字可以補：要看得出來
        $this->assertSame(22, SiteStats::latest()['members']['total'], '後台照算');
        $this->assertNull(SiteStats::latestPublic());
        $this->get(route('stats'))->assertOk()->assertSee('統計資料準備中');

        $this->artisan('stats:snapshot --public')->assertFailed();   // 月中手動下 --public 也不換
        $this->assertNull(SiteStats::latestPublic());

        $this->travelTo(now()->setDate(2027, 1, 31)->setTime(23, 50));
        $this->artisan('stats:snapshot --public')->assertSuccessful();
        $file = SiteStats::latestPublic();
        $this->member('女', 32);
        foreach (['{壞掉', '[]', '{"members":{}}', null] as $bad) {
            $this->travelTo(now()->setDate(2027, 2, 15)->setTime(5, 20));
            $bad === null ? Storage::disk('local')->delete(SiteStats::PUBLIC_FILE) : Storage::disk('local')->put(SiteStats::PUBLIC_FILE, $bad);
            $this->get(route('stats'))->assertOk()->assertSee('統計資料準備中');
            $this->artisan('stats:snapshot')->assertSuccessful();
            $this->assertSame($file, SiteStats::latestPublic(), '救回來的是 1/31 那份，不是今天的');
        }
    }

    // 小鹿 1/1 審 0.51.10 第 2 項：月底 23:50 那次沒跑到 → 隔天起第一次排程用月底當天的數字補發
    public function test_missed_month_end_is_published_later_with_month_end_numbers(): void
    {
        foreach (range(1, 22) as $i) {
            $this->member('女', 32);
        }
        $this->travelTo(now()->setDate(2026, 12, 31)->setTime(23, 50));
        $this->artisan('stats:snapshot --public')->assertSuccessful();
        $dec = SiteStats::latestPublic();

        $this->travelTo(now()->setDate(2027, 1, 31)->setTime(5, 20));
        $this->member('女', 32);
        $this->artisan('stats:snapshot')->assertSuccessful();
        $this->assertSame($dec, SiteStats::latestPublic(), '1/31 早上那次還不換');

        foreach (range(1, 10) as $i) {     // 23:50 沒跑到；2/3 主機才回來，這時已經多了 10 人
            $this->member('女', 32);
        }
        $this->travelTo(now()->setDate(2027, 2, 3)->setTime(5, 20));
        $this->artisan('stats:snapshot')->assertSuccessful();
        $p = SiteStats::latestPublic();
        $this->assertSame(23, $p['members']['total'], '補的是 1/31 的數字');
        $this->assertStringStartsWith('2027-01-31T05:20', $p['computed_at']);
        $this->assertArrayNotHasKey('logins', $p);
        $this->get(route('stats'))->assertSee('這次是 2027/1/31');
        $this->artisan('stats:snapshot')->assertSuccessful();
        $this->assertSame($p, SiteStats::latestPublic(), '再跑一次不會再換');

        // 2/28 整天都沒開機：沒有月底的數字，不補、要報錯，前台留 1/31 那份
        $this->travelTo(now()->setDate(2027, 3, 1)->setTime(5, 20));
        $this->artisan('stats:snapshot')->assertFailed();
        $this->assertSame($p, SiteStats::latestPublic());
        $this->assertSame(33, SiteStats::latest()['members']['total'], '後台照算');
    }

    // 小鹿 1/1 第二輪第 1 點：少一欄、型別不對也算壞檔；前台檔和月底備份同一套檢查
    public function test_missing_fields_or_wrong_types_are_treated_as_broken_in_both_files(): void
    {
        $disk = Storage::disk('local');
        $this->member('女', 32);
        $this->travelTo(now()->setDate(2027, 1, 31)->setTime(23, 50));
        $this->artisan('stats:snapshot --public')->assertSuccessful();
        $good = SiteStats::latestPublic();
        $backup = SiteStats::monthEndFile(now());
        $this->assertSame('site-stats-month-end-2027-01.json', $backup);

        $bad = [];
        foreach (SiteStats::PUBLIC_KEYS as $k) {
            $bad["少 $k"] = array_diff_key($good, [$k => 1]);
            $bad["$k 是 null"] = [$k => null] + $good;
            $bad["$k 是字"] = [$k => '壞'] + $good;
        }
        foreach (['age' => 'm', 'region' => 'n', 'marital' => 'name', 'yearly' => 'gifts'] as $k => $field) {
            $bad["$k 空的"] = [$k => []] + $good;
            $rows = $good[$k];
            unset($rows[0][$field]);
            $bad["$k 少 $field"] = [$k => $rows] + $good;
        }
        $bad['人數是字串'] = ['members' => ['total' => '1'] + $good['members']] + $good;
        $bad['人數是負的'] = ['members' => ['f' => -1] + $good['members']] + $good;
        $bad['時間是今天'] = ['computed_at' => 'today'] + $good;
        $bad['合計對不上'] = ['members' => ['total' => 99] + $good['members']] + $good;
        // 小鹿 1/1 第三輪第 1 點：列數、順序、分類名稱要跟固定的一樣，年份要剛好是那五年
        foreach (['age' => 'band', 'region' => 'name', 'marital' => 'name', 'yearly' => 'year'] as $k => $field) {
            $rows = $good[$k];
            $bad["$k 少最後一列"] = [$k => array_slice($rows, 0, -1)] + $good;
            $bad["$k 少第一列"] = [$k => array_slice($rows, 1)] + $good;
            $bad["$k 只剩一列"] = [$k => [$rows[0]]] + $good;
            $bad["$k 多一列重複的"] = [$k => [...$rows, $rows[0]]] + $good;
            $bad["$k 重複一列、列數不變"] = [$k => [$rows[0], ...array_slice($rows, 0, 1), ...array_slice($rows, 2)]] + $good;
            $bad["$k 順序反了"] = [$k => array_reverse($rows)] + $good;
            $wrong = $rows;
            $wrong[1][$field] = $k === 'yearly' ? 1999 : '已婚';
            $bad["$k 分類名稱錯"] = [$k => $wrong] + $good;
        }
        $bad['年份是去年算的那五年'] = ['yearly' => array_map(fn ($r) => ['year' => $r['year'] - 1] + $r, $good['yearly'])] + $good;
        $bad['年份是字串'] = ['yearly' => array_map(fn ($r) => ['year' => (string) $r['year']] + $r, $good['yearly'])] + $good;

        $this->travelTo(now()->setDate(2027, 2, 15)->setTime(5, 20));
        foreach ($bad as $why => $data) {
            $disk->put(SiteStats::PUBLIC_FILE, json_encode($data));
            $this->assertNull(SiteStats::latestPublic(), $why);
            $this->get(route('stats'))->assertOk()->assertSee('統計資料準備中');
            $this->assertTrue(SiteStats::publishMissed(), $why);
            $this->assertEquals($good, SiteStats::latestPublic(), $why);
        }
        foreach ($bad as $why => $data) {   // 備份壞了：不可以拿去補
            $disk->put($backup, json_encode($data));
            $disk->put(SiteStats::PUBLIC_FILE, '{壞掉');
            $this->assertFalse(SiteStats::publishMissed(), $why);
            $this->assertSame('{壞掉', $disk->get(SiteStats::PUBLIC_FILE), $why);
        }
    }

    // 第 2 點：月底當天早上前台檔不見，要救回上個月的；而且這個月的候補照留，兩份不互相蓋掉
    public function test_month_end_morning_restores_last_month_and_keeps_both_backups(): void
    {
        $disk = Storage::disk('local');
        $this->member('女', 32);
        $this->travelTo(now()->setDate(2026, 12, 31)->setTime(23, 50));
        $this->artisan('stats:snapshot --public')->assertSuccessful();
        $dec = SiteStats::latestPublic();

        $this->member('女', 32);
        $this->travelTo(now()->setDate(2027, 1, 31)->setTime(5, 20));
        $disk->delete(SiteStats::PUBLIC_FILE);
        $this->artisan('stats:snapshot')->assertSuccessful();
        $this->assertSame($dec, SiteStats::latestPublic(), '早上第一次跑：救回 12/31');
        $disk->delete(SiteStats::PUBLIC_FILE);      // 候補已經存了，前台檔又不見
        $this->artisan('stats:snapshot')->assertSuccessful();
        $this->assertSame($dec, SiteStats::latestPublic(), '再跑一次：還是 12/31，不是今天早上的');

        // 23:50 沒跑到，2/1 補發 1/31 早上的
        $this->travelTo(now()->setDate(2027, 2, 1)->setTime(5, 20));
        $this->artisan('stats:snapshot')->assertSuccessful();
        $this->assertSame(2, SiteStats::latestPublic()['members']['total']);
        $this->assertStringStartsWith('2027-01-31T05:20', SiteStats::latestPublic()['computed_at']);

        foreach ([[2027, 2, 28], [2027, 3, 31]] as [$y, $m, $d]) {
            $this->travelTo(now()->setDate($y, $m, $d)->setTime(23, 50));
            $this->artisan('stats:snapshot --public')->assertSuccessful();
        }
        $left = array_values(array_filter($disk->files(), fn ($f) => str_starts_with($f, SiteStats::MONTH_END_PREFIX)));
        sort($left);
        $this->assertSame(['site-stats-month-end-2027-01.json', 'site-stats-month-end-2027-02.json', 'site-stats-month-end-2027-03.json'], $left, '只留最近三個月');
    }

    // 月底整天停機、前台檔又壞掉：上上個月的備份不可以拿來補，要報錯
    public function test_whole_month_end_day_down_never_publishes_an_older_backup(): void
    {
        $this->member('女', 32);
        $this->travelTo(now()->setDate(2027, 1, 31)->setTime(23, 50));
        $this->artisan('stats:snapshot --public')->assertSuccessful();
        Storage::disk('local')->put(SiteStats::PUBLIC_FILE, '{壞掉');
        $this->travelTo(now()->setDate(2027, 3, 1)->setTime(5, 20));
        $this->artisan('stats:snapshot')->assertFailed();
        $this->assertNull(SiteStats::latestPublic());
        $this->get(route('stats'))->assertOk()->assertSee('統計資料準備中');
        $this->assertNotNull(SiteStats::latest(), '後台照算');
    }

    // 第 3 點：寫不進去要回失敗，原本的檔一個字都不能動，也不留暫存檔
    public function test_failed_writes_return_an_error_and_keep_the_old_files(): void
    {
        $this->member('女', 32);
        $this->travelTo(now()->setDate(2026, 12, 31)->setTime(23, 50));
        $this->artisan('stats:snapshot --public')->assertSuccessful();
        $real = Storage::disk('local');
        $before = fn () => array_map(fn ($f) => $real->get($f), [SiteStats::FILE, SiteStats::PUBLIC_FILE]);
        $old = $before();
        $this->member('女', 32);
        $this->travelTo(now()->setDate(2027, 1, 31)->setTime(23, 50));

        foreach (['put 回 false', '只寫進一半', '權限設定失敗', '換檔失敗'] as $case) {
            $fake = \Mockery::mock($real)->makePartial();
            if ($case === 'put 回 false') {
                $fake->shouldReceive('put')->andReturn(false);
            } elseif ($case === '只寫進一半') {
                $fake->shouldReceive('put')->andReturnUsing(fn ($f, $c) => $real->put($f, substr($c, 0, 50)));
            } elseif ($case === '權限設定失敗') {      // 第三輪第 3 點：chmod 對著不存在的檔，一定失敗
                $fake->shouldReceive('path')->andReturnUsing(fn ($f) => $real->path(str_ends_with($f, '.tmp') ? 'no-such-dir/x' : $f));
            } else {
                $fake->shouldReceive('move')->andReturn(false);
            }
            Storage::set('local', $fake);
            $this->artisan('stats:snapshot --public')->assertFailed();
            Storage::set('local', $real);
            $this->assertSame($old, $before(), $case);
            $this->assertSame([], array_filter($real->files(), fn ($f) => str_ends_with($f, '.tmp')), $case);
        }

        // 後台那份存好了、只有前台那份換不過去：也要回失敗，隔天用月底的備份補上
        $fake = \Mockery::mock($real)->makePartial();
        $fake->shouldReceive('move')->andReturnUsing(fn ($from, $to) => $to === SiteStats::PUBLIC_FILE ? false : $real->move($from, $to));
        Storage::set('local', $fake);
        $this->artisan('stats:snapshot --public')->assertFailed();
        $this->assertSame($old[1], $real->get(SiteStats::PUBLIC_FILE));
        $this->travelTo(now()->setDate(2027, 2, 1)->setTime(5, 20));
        $this->artisan('stats:snapshot')->assertFailed();       // 補發也寫不進去：回失敗，但後台照更新
        $this->assertStringStartsWith('2027-02-01', SiteStats::latest()['computed_at']);
        Storage::set('local', $real);
        $this->artisan('stats:snapshot')->assertSuccessful();
        $this->assertSame(2, SiteStats::latestPublic()['members']['total']);
        $this->assertStringStartsWith('2027-01-31T23:50', SiteStats::latestPublic()['computed_at']);
        $this->assertSame('0664', substr(sprintf('%o', fileperms($real->path(SiteStats::PUBLIC_FILE))), -4));
    }

    // 小鹿 1/1 第三輪第 2 點：兩支同時寫，暫存檔不可以是同一個；一支失敗也只清自己的
    public function test_interleaved_writes_use_their_own_temp_files(): void
    {
        $this->member('女', 32);
        $this->travelTo(now()->setDate(2027, 1, 31)->setTime(23, 50));
        $real = Storage::disk('local');

        foreach ([false, true] as $innerFails) {
            $seen = [];
            $nested = false;
            $fake = \Mockery::mock($real)->makePartial();
            $fake->shouldReceive('put')->andReturnUsing(function ($f, $c) use ($real, &$seen, &$nested, $innerFails) {
                $seen[] = $f;
                $ok = $real->put($f, $c);
                if (! $nested) {          // 第一支剛寫完暫存檔、還沒換：第二支這時從頭跑完
                    $nested = true;
                    $this->member('女', 32);
                    try {
                        SiteStats::snapshot(true);
                        $this->assertFalse($innerFails);
                    } catch (\RuntimeException) {
                        $this->assertTrue($innerFails);
                    }

                    return $ok;
                }

                return $innerFails && count($seen) === 2 ? false : $ok;
            });
            Storage::set('local', $fake);
            SiteStats::snapshot(true);   // 第一支照樣寫得完，不會丟錯
            Storage::set('local', $real);
            $this->assertSame(count($seen), count(array_unique($seen)), '每次的暫存檔名都不一樣');
            $this->assertNotNull(SiteStats::latest());
            $this->assertNotNull(SiteStats::latestPublic());
            $this->assertSame([], array_filter($real->files(), fn ($f) => str_ends_with($f, '.tmp')));
        }

        // 別人的暫存檔：自己失敗時不可以刪
        $real->put(SiteStats::FILE . '.other.tmp', '別人的');
        $fake = \Mockery::mock($real)->makePartial();
        $fake->shouldReceive('move')->andReturn(false);
        Storage::set('local', $fake);
        $this->artisan('stats:snapshot')->assertFailed();
        Storage::set('local', $real);
        $this->assertSame([SiteStats::FILE . '.other.tmp'], array_values(array_filter($real->files(), fn ($f) => str_ends_with($f, '.tmp'))));
    }

    // 每天那支和月底那支用同一把鎖：有人在跑就等，等不到回失敗、什麼都不動；鎖放開就能跑
    public function test_both_commands_share_one_lock(): void
    {
        config(['loveuno.stats_lock_wait' => 0]);
        $this->member('女', 32);
        $this->travelTo(now()->setDate(2027, 1, 31)->setTime(23, 50));
        $this->artisan('stats:snapshot --public')->assertSuccessful();
        $disk = Storage::disk('local');
        $before = [$disk->get(SiteStats::FILE), $disk->get(SiteStats::PUBLIC_FILE)];
        $this->member('女', 32);

        SiteStats::locked(function () use ($disk, $before) {
            foreach (['stats:snapshot', 'stats:snapshot --public'] as $cmd) {
                $this->artisan($cmd)->expectsOutputToContain('另一支現況統計還在跑')->assertFailed();
                $this->assertSame($before, [$disk->get(SiteStats::FILE), $disk->get(SiteStats::PUBLIC_FILE)], $cmd);
            }
        });
        try {       // 做到一半丟錯，鎖也要放開
            SiteStats::locked(fn () => throw new \LogicException('中途壞掉'));
        } catch (\LogicException) {
        }
        $this->artisan('stats:snapshot --public')->assertSuccessful();
        $this->assertSame(2, SiteStats::latestPublic()['members']['total']);
    }

    // 23:5x 在等鎖、輪到時已經隔天：不可以把隔天的數字當月底的公開
    public function test_public_run_that_slips_past_midnight_changes_nothing(): void
    {
        $this->member('女', 32);
        $this->travelTo(now()->setDate(2027, 1, 31)->setTime(23, 59, 50));
        $real = Storage::disk('local');
        $fake = \Mockery::mock($real)->makePartial();
        $fake->shouldReceive('path')->andReturnUsing(function ($f) use ($real) {
            if ($f === SiteStats::LOCK_FILE) {      // 等到鎖的時候已經 2/1 了
                $this->travelTo(now()->setDate(2027, 2, 1)->setTime(0, 0, 5));
            }

            return $real->path($f);
        });
        Storage::set('local', $fake);
        $this->artisan('stats:snapshot --public')->assertFailed();
        $this->assertSame('2027-02-01', now()->toDateString());
        $this->assertNull(SiteStats::latestPublic());
        $this->assertNull(SiteStats::latest());
    }

    // 第三輪附註：後台那份少了後台才用的欄位，也當成還沒算過，不可以變成錯誤頁
    public function test_admin_file_missing_admin_fields_is_treated_as_broken(): void
    {
        $admin = User::factory()->create();
        $admin->forceFill(['is_admin' => true])->save();
        $this->gift($this->member('女', 32), $this->member('男', 33), now()->subDays(40));
        SiteStats::snapshot();
        $good = SiteStats::latest();
        $this->assertNotNull($good);
        $this->assertNotSame([], $good['got_gift']);
        $this->assertNotSame([], $good['signups']);

        $bad = [];
        foreach (array_diff(array_keys($good), SiteStats::PUBLIC_KEYS) as $k) {
            $bad["少 $k"] = array_diff_key($good, [$k => 1]);
            $bad["$k 是 null"] = [$k => null] + $good;
            $bad["$k 是字"] = [$k => '壞'] + $good;
        }
        foreach (['photo', 'phone', 'church'] as $k) {
            $bad["少 members.$k"] = ['members' => array_diff_key($good['members'], [$k => 1])] + $good;
            $bad["少 members.$k.f"] = ['members' => [$k => ['m' => 1]] + $good['members']] + $good;
        }
        $bad['少 logins.d90'] = ['logins' => array_diff_key($good['logins'], ['d90' => 1])] + $good;
        $bad['少 gift_back.f.pct'] = ['gift_back' => ['f' => ['n' => 1, 'people' => 1]] + $good['gift_back']] + $good;
        $bad['got_gift 少 pct'] = ['got_gift' => ['m' => ['29 歲以下' => ['n' => 1]]]] + $good;
        $bad['signups 少 pct'] = ['signups' => [['year' => 2027, 'n' => 1]]] + $good;
        foreach ($bad as $why => $data) {
            Storage::disk('local')->put(SiteStats::FILE, json_encode($data));
            $this->assertNull(SiteStats::latest(), $why);
            $this->actingAs($admin)->get(route('admin.stats'))->assertOk();
        }
    }

    public function test_phone_reminder_skips_a_gender_with_no_members(): void
    {
        // 小布 12/20 C2：某一性別 0 人時不要印成「男生 %」
        $base = [
            'members' => ['m' => 0, 'f' => 100, 'phone' => ['m' => 0, 'f' => 30]],
            'age' => [['band' => '29 歲以下', 'm' => 0, 'f' => 50]],
            'gift_back' => [], 'top10' => [], 'got_gift' => [], 'yearly' => [],
        ];
        $text = implode("\n", SiteStats::reminders($base));
        $this->assertStringContainsString('手機認證還有效的只有女生 30%', $text);
        $this->assertStringNotContainsString('男生 %', $text);
    }

    public function test_tiles_give_screen_readers_the_final_number_and_second_line_is_dashed(): void
    {
        // 小布 12/20 C3：數字跳動時讀屏不要唸到中間值；第 6 點：第二條折線虛線
        $html = (string) Chart::tiles([['label' => '活躍交友會員', 'text' => '1,632']]);
        $this->assertStringContainsString('<span class="stat-num" aria-hidden="true">1,632</span><span class="visually-hidden">1,632</span>', $html);

        $line = (string) Chart::line('每年', ['2025', '2026'], [
            ['name' => '禮物', 'color' => Chart::VIOLET, 'values' => [['v' => 10, 'text' => '10'], ['v' => 20, 'text' => '20']]],
            ['name' => '紙條', 'color' => Chart::ORANGE, 'values' => [['v' => 5, 'text' => '5'], ['v' => 8, 'text' => '8']]],
        ]);
        $this->assertSame(1, substr_count($line, 'stroke-dasharray'), '只有第二條是虛線');
        $this->assertMatchesRegularExpression('/stroke="' . Chart::ORANGE . '" stroke-dasharray="6 4"/', $line);

        // C1：「少於 10」不數
        $js = file_get_contents(public_path('js/chart-motion.js'));
        $this->assertStringContainsString("if (/^少於/.test(orig.trim())) { return; }", $js);
    }
}
