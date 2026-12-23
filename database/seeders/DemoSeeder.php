<?php

namespace Database\Seeders;

use App\Models\Diary;
use App\Models\DiaryComment;
use App\Models\DiaryPrayer;
use App\Models\Profile;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

// 11/8 會員大會展示用的假會員與日記（Asana 1215470856990770）。
// 全部 is_demo=true、email 用 .invalid（不會寄到任何人）、密碼是隨機亂碼（不能登入）。
// 可以重跑：先刪掉舊的示範資料再建。正式開放前用 User::where('is_demo', true)->delete() 清掉。
class DemoSeeder extends Seeder
{
    private const MEMBERS = [
        ['晨光', '女', 1994, '台北市', '國小老師', '喜歡清晨讀經，假日會去爬山。在教會兒童主日學服事。', '願意一起禱告、一起成長的人。'],
        ['小麥', '男', 1990, '新竹市', '工程師', '平常寫程式，週末在敬拜團彈吉他。', '真誠、有幽默感，願意分享生活。'],
        ['橄欖樹', '女', 1988, '台中市', '護理師', '輪班的生活讓我更珍惜每個安靜的時刻。', '溫柔、能彼此體諒的弟兄。'],
        ['約書亞', '男', 1992, '高雄市', '業務', '喜歡打籃球，也喜歡煮咖哩給小組吃。', '一起服事、一起吃飯聊天的姊妹。'],
        ['百合', '女', 1996, '桃園市', '設計師', '畫畫、拍照、整理花草，是我放鬆的方式。', '看重信仰，也懂得欣賞生活小事的人。'],
        ['大衛', '男', 1985, '台南市', '會計師', '數字工作之外，最愛的是帶青少年團契。', '成熟穩重，願意建立家庭的姊妹。'],
        ['路得', '女', 1991, '新北市', '社工', '陪伴弱勢家庭是我的呼召。', '心裡柔軟、願意付出的人。'],
        ['以馬內利', '男', 1995, '嘉義市', '研究生', '正在寫論文，偶爾去咖啡廳發呆。', '可以一起讀書、一起聊信仰的姊妹。'],
        ['恩典', '女', 1987, '宜蘭縣', '公務員', '週末會回老家幫忙種菜。', '踏實、孝順的弟兄。'],
        ['提摩太', '男', 1993, '台北市', '物理治療師', '喜歡游泳和慢跑，在教會負責音控。', '開朗、愛笑的姊妹。'],
        ['馬利亞', '女', 1989, '花蓮縣', '幼兒園老師', '每天被小朋友逗笑，也被他們教會很多事。', '有耐心、喜歡小孩的人。'],
        ['但以理', '男', 1986, '台中市', '廚師', '用料理照顧人，是我表達愛的方式。', '願意一起經營生活的姊妹。'],
    ];

    private const DIARIES = [
        ['今天的晨禱', '早上五點半醒來，窗外還是暗的。讀詩篇 23 篇，「祂使我躺臥在青草地上」，心裡很安靜。求主帶領今天的每一件事。'],
        ['小組聚會的咖哩', '這週輪到我準備晚餐，煮了一大鍋咖哩。大家邊吃邊分享這週的掙扎和感恩，覺得很溫暖。'],
        ['爬山的時候想到的', '走到半山腰很累，想放棄。旁邊的弟兄說：「再走一點，上面風景很好。」信仰的路好像也是這樣。'],
        ['值大夜班', '凌晨三點，病房很安靜。替一位阿嬤禱告，她握著我的手說謝謝。累，但很有意義。'],
        ['第一次帶敬拜', '緊張到手一直抖，彈錯了兩個和弦。結束後牧師說：「神看的是心。」鬆了一口氣。'],
        ['雨天的咖啡廳', '下雨，躲進咖啡廳寫論文。寫不出來的時候，就讀一段經文，再寫一點點。'],
        ['回老家種菜', '幫爸媽拔草、種地瓜葉。爸爸說：「種下去要等，急不來。」好像在說等候這件事。'],
        ['青少年團契', '今天跟孩子們聊「什麼是真正的朋友」。他們的回答比我想的還要成熟。'],
        ['感恩的一週', '工作上的難題解決了，也和久沒聯絡的朋友和好。數算恩典，發現比想像中多。'],
        ['一個人的週末', '有時候會覺得孤單。但這個週末學著好好陪自己：整理房間、煮一頓飯、早點睡。'],
        ['讀完一本書', '讀完《屬靈操練禮讚》，最有感的是「安靜」這一章。想試著每天留十分鐘不滑手機。'],
        ['主日的詩歌', '今天唱〈奇異恩典〉，唱到第三段突然很想哭。謝謝主一路的保守。'],
    ];

    // 示範留言（設計稿 DiaryWall 的「為你禱告」「謝謝」那種短短的回應）
    private const COMMENTS = ['為你禱告', '阿們！願主賜你平安', '謝謝你的分享，很受激勵', '我也有一樣的感受', '加油，一起努力'];

    public function run(): void
    {
        DB::transaction(function () {
            // 只刪示範會員；從舊站測試庫匯入的帳號（legacy_id 有值）也是 is_demo，但不在這裡刪，免得重種就要重匯
            // 11/6 起同工演故事的帳號（真實信箱）也標 is_demo：只刪 .invalid 信箱的示範會員，同工帳號不會被重種刪掉
            User::where('is_demo', true)->whereNull('legacy_id')->where('email', 'like', '%.invalid')->delete(); // profiles、diaries 會跟著刪（cascade）

            $users = [];
            foreach (self::MEMBERS as $i => [$name, $gender, $year, $place, $job, $intro, $hope]) {
                $user = User::create([
                    'name' => $name,
                    'email' => sprintf('demo%02d@loveuno-demo.invalid', $i + 1),
                    'password' => Str::random(48),
                    'is_demo' => true,
                ]);
                $user->forceFill(['email_verified_at' => now(), 'phone_verified_at' => now(), 'profile_completed_at' => now()])->save(); // 示範會員不用真的收簡訊；直接算開通
                Profile::create([
                    'user_id' => $user->id,
                    'gender' => $gender,
                    'birth_year' => $year,
                    'live_place' => $place,
                    'job' => $job,
                    'church' => '',
                    'church_visible' => false,
                    'intro' => $intro,
                    'hope' => $hope,
                ]);
                // 戀愛履歷：每位挑不同的選項，展示時看得到這一塊
                $love = [];
                foreach (\App\Support\LoveHistory::QUESTIONS as $k => [$label, $options]) {
                    $love[$k] = $options[($i + strlen($k)) % count($options)];
                }
                Profile::where('user_id', $user->id)->update(['love_history' => json_encode($love + ['cvmemreason' => '', 'cvnote' => '希望兩個人一起服事、一起成長。'], JSON_UNESCAPED_UNICODE)]);
                $users[] = $user;
            }

            // 日記分給前幾位會員，日期往前排；最後一篇設成不公開，展示「只有自己看得到」
            $day = now()->startOfDay();
            $diaries = [];
            foreach (self::DIARIES as $i => [$title, $body]) {
                $diaries[] = $users[$i % count($users)]->diaries()->create([
                    'title' => $title,
                    'body' => $body,
                    'visibility' => $i === count(self::DIARIES) - 1 ? 'private' : 'public',
                    'is_prayer' => $i % 3 === 0, // 每三篇有一篇是代禱
                    'published_on' => $day->copy()->subDays($i * 2),
                ]);
            }

            // 展示「為你禱告」和留言：公開的日記，由其他示範會員來禱告、留言
            foreach ($diaries as $i => $diary) {
                if ($diary->visibility !== 'public') {
                    continue;
                }
                $others = array_values(array_filter($users, fn ($u) => $u->id !== $diary->user_id));
                foreach (array_slice($others, $i % 2, 1 + $i % 4) as $u) {
                    DiaryPrayer::create(['diary_id' => $diary->id, 'user_id' => $u->id]);
                }
                foreach (array_slice(self::COMMENTS, $i % count(self::COMMENTS), $i % 3) as $k => $text) {
                    $c = new DiaryComment(['body' => $text]);
                    $c->forceFill(['diary_id' => $diary->id, 'user_id' => $others[$k % count($others)]->id])->save();
                }
            }
        });
    }
}
