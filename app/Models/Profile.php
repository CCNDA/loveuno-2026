<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['user_id', 'gender', 'birth_year', 'birth_month', 'birth_day', 'live_place', 'church', 'church_visible', 'church_country', 'church_oid', 'job', 'intro', 'hope',
    'pref_gender', 'pref_age_min', 'pref_age_max', 'pref_place',
    'pref_marital', 'pref_faith', 'pref_height_min', 'pref_height_max', 'pref_weight_min', 'pref_weight_max', 'pref_has_photo',
    'real_name', 'home_phone', 'faith', 'marital', 'children', 'education', 'blood_type', 'height', 'weight', 'smoking', 'drinking',
    'family_planning', 'headline', 'verse_book', 'verse_chapter', 'verse_verse', 'verse_text', 'languages', 'hobbies', 'sports', 'love_history'])]
// 轉成陣列／JSON 時不輸出：生日月日（只拿來算「生日快到了」，10/29「3A」）、真實姓名與住家電話（只有管理員看得到，10/29「1B」）
#[Hidden(['birth_month', 'birth_day', 'real_name', 'home_phone'])]
class Profile extends Model
{
    // 個人化封面 10 張（設計稿 個人相簿 69:6213，由左到右、由上到下）：插圖上的經文出處，給螢幕閱讀器念
    public const COVER_PRESETS = [
        1 => '詩篇 143:8', 2 => '約翰一書 4:16', 3 => '哥林多前書 13:4-5', 4 => '以弗所書 4:2', 5 => '以弗所書 3:16-17',
        6 => '約翰一書 4:12', 7 => '以賽亞書 43:4', 8 => '箴言 3:3-4', 9 => '以弗所書 5:25-26', 10 => '羅馬書 13:8',
    ];

    // 封面插圖上的經文全文（照 Figma 個人相簿 69:6213 的文字）：手機版封面太窄、圖裡的字太小，改用網頁文字顯示（熊叔叔 11/6）
    public const COVER_VERSES = [
        1 => '求你使我清晨得聽你慈愛之言，因我倚靠你；求你使我知道當行的路，因我的心仰望你。',
        2 => '神愛我們的心，我們也知道也信。神就是愛；住在愛裡面的，就是住在神裡面，神也住在他裡面。',
        3 => '愛是恆久忍耐，又有恩慈；愛是不嫉妒；愛是不自誇，不張狂，不做害羞的事，不求自己的益處，不輕易發怒，不計算人的惡。',
        4 => '凡事謙虛、溫柔、忍耐，用愛心互相寬容。',
        5 => '求他按著他豐盛的榮耀，藉著他的靈，叫你們心裡的力量剛強起來，使基督因你們的信，住在你們心裡，叫你們的愛心有根有基。',
        6 => '從來沒有人見過神，我們若彼此相愛，神就住在我們裡面，愛他的心在我們裡面得以完全了。',
        7 => '因我看你為寶為尊；又因我愛你，所以我使人代替你，使列邦人替換你的生命。',
        8 => '不可使慈愛、誠實離開你，要繫在你頸項上，刻在你心版上。這樣，你必在神和世人眼前蒙恩寵，有聰明。',
        9 => '你們作丈夫的，要愛你們的妻子，正如基督愛教會，為教會捨己。要用水藉著道把教會洗淨，成為聖潔。',
        10 => '凡事都不可虧欠人，惟有彼此相愛要常以為虧欠，因為愛人的就完全了律法。',
    ];

    // 手機版封面：經文疊在插圖上的位置（left／center／right、離邊幾 %）與插圖下面補的底色（熊叔叔 11/6 選 C）
    public const COVER_LAYOUT = [
        1 => ['center', 0, 'linear-gradient(90deg, #c5c7e2 50%, #fff7e6 50%)'],
        2 => ['center', 0, 'linear-gradient(90deg, #f9e3c6 50%, #d9e8e1 50%)'],
        3 => ['left', 8.3, '#fff1d0'],
        4 => ['left', 8.7, '#c3ecec'],
        5 => ['left', 8.3, '#e1e7c3'],
        6 => ['center', 0, 'linear-gradient(90deg, #fff7e6 50%, #f9e3c6 50%)'],
        7 => ['left', 8.3, '#fff7e6'],
        8 => ['right', 8.3, '#c2ebeb'],
        9 => ['left', 8.3, '#f4e3d3'],
        10 => ['right', 7.6, '#f7d8e9'],
    ];

    public function coverPreset(): int
    {
        return isset(self::COVER_PRESETS[(int) $this->cover_preset]) ? (int) $this->cover_preset : 1;
    }

    protected $primaryKey = 'user_id';

    public $incrementing = false;

    // 「最近更新」（Asana 1221374392480982）：會員自己（登入者就是這位）改了資料才寫 content_updated_at。
    // 管理員在後台改婚姻狀態、審照片、審愛情故事不算（小布 12/10 審查）；舊站同步、排程沒有登入者，也不算——
    // 不然每 15 分鐘同步一次就會全部變成「今天」；舊站的時間由 legacy:sync-activity 搬
    // 基本資料填完：點數任務「個人資料」的同一套條件（Points::checkTasks）
    public function basicComplete(): bool
    {
        return trim((string) $this->live_place) !== '' && trim((string) $this->job) !== ''
            && collect(['faith', 'marital', 'children', 'education', 'blood_type', 'smoking', 'drinking'])->every(fn ($k) => (string) $this->{$k} !== '');
    }

    protected static function booted(): void
    {
        // 舊站交友檔案「沒填完」（complete1 = 0）被藏起來的人，本人在新版把基本資料填完就出現（熊叔叔 2026-12-12 TG 甲）。
        // 只認本人登入改的（同下面 content_updated_at 的判斷）；本人在舊站「關閉檔案」的（-1、-2）不解開
        static::saved(function (self $p) {
            if (! auth()->check() || (int) auth()->id() !== (int) $p->user_id || ! $p->basicComplete()) {
                return;
            }
            \Illuminate\Support\Facades\DB::table('users')->where('id', $p->user_id)->where('legacy_profile_state', 0)->whereNull('legacy_profile_opened_at')
                ->update(['legacy_profile_opened_at' => now(), 'legacy_profile_hidden' => false]);
        });
        static::saving(function (self $p) {
            if (! auth()->check() || (int) auth()->id() !== (int) $p->user_id) {
                return;
            }
            if (array_diff(array_keys($p->getDirty()), ['created_at', 'updated_at', 'content_updated_at']) !== []) {
                $p->content_updated_at = now();
            }
        });
    }

    protected function casts(): array
    {
        return [
            'preferences_saved_at' => 'datetime',
            'pref_has_photo' => 'boolean',
            'church_visible' => 'boolean',
            'church_oid' => 'integer',
            'birth_year' => 'integer',
            'height' => 'integer',
            'weight' => 'integer',
            'verse_chapter' => 'integer',
            'verse_verse' => 'integer',
            'languages' => 'array',
            'hobbies' => 'array',
            'sports' => 'array',
            'love_history' => 'array',
            'photo_updated_at' => 'datetime',
            'cover_updated_at' => 'datetime',
            'content_updated_at' => 'datetime',
        ];
    }

    // 會員檔案「個人資料」分頁要列的欄位（空的不列）
    public function detailRows(): array
    {

        return array_filter([
            '性別' => $this->gender !== '' ? $this->genderLabel() : null,
            '年齡' => $this->ageLabel(),
            '居住地' => $this->live_place,
            '信仰' => $this->faith,
            '婚姻狀況' => $this->marital,
            '子女人數' => $this->children,
            '教育程度' => $this->education,
            '職業' => $this->job,
            '是否喝酒' => $this->drinking,
            '是否抽菸' => $this->smoking,
            '血型' => $this->blood_type,
            '計劃生育' => $this->family_planning,
            '身高' => $this->height ? $this->height . ' cm' : null,
            '體重' => $this->weight ? $this->weight . ' kg' : null,
            '教會' => $this->church_visible ? $this->church : null,
        ], fn ($v) => $v !== null && $v !== '');
    }

    // 會員檔案「個人資料」分三小組、每組一個圖示（熊叔叔 2026-12-19 選「乙＋合一頁」，票 1221054502905594）。
    // 組名 => [圖示名稱, 欄位標籤…]；標籤要跟 detailRows() 的 key 一樣。圖示見 members/partials/profile-icon.blade.php
    public const DETAIL_GROUPS = [
        '基本資料' => ['basic', '性別', '年齡', '居住地', '婚姻狀況', '子女人數', '身高', '體重', '血型'],
        '信仰與工作' => ['faith', '信仰', '教會', '教育程度', '職業'],
        '生活習慣' => ['life', '是否喝酒', '是否抽菸', '計劃生育'],
    ];

    // 速覽膠囊：卡片最上面一排，一眼看到的重點（只放有填的）
    public const QUICK_FACTS = ['年齡', '居住地', '信仰', '婚姻狀況'];

    // detailRows() 照 DETAIL_GROUPS 分組：[組名 => ['icon' => 圖示, 'rows' => [標籤 => 內容]]]。
    // 沒填的欄位、整組都沒填的組不列；detailRows() 以後加了欄位、這裡忘了分組，也不會漏：放進最後一組
    public function detailGroups(): array
    {
        $rows = $this->detailRows();
        $groups = [];
        foreach (self::DETAIL_GROUPS as $group => $spec) {
            $icon = array_shift($spec);
            foreach ($spec as $label) {
                if (array_key_exists($label, $rows)) {
                    $groups[$group]['icon'] = $icon;
                    $groups[$group]['rows'][$label] = $rows[$label];
                    unset($rows[$label]);
                }
            }
        }
        if (! empty($rows)) {
            $last = array_key_last(self::DETAIL_GROUPS);
            $groups[$last]['icon'] = self::DETAIL_GROUPS[$last][0];
            $groups[$last]['rows'] = ($groups[$last]['rows'] ?? []) + $rows;
        }

        return $groups;
    }

    // 速覽膠囊的內容：[標籤 => 內容]，順序照 QUICK_FACTS
    public function quickFacts(): array
    {
        $rows = $this->detailRows();
        $facts = [];
        foreach (self::QUICK_FACTS as $label) {
            if (array_key_exists($label, $rows)) {
                $facts[$label] = $rows[$label];
            }
        }

        return $facts;
    }

    // 「自我介紹」分頁有沒有東西可以看
    public function hasIntroduction(): bool
    {
        return ($this->headline ?? '') !== '' || $this->intro || ($this->verse_book ?? '') !== '' || ($this->verse_text ?? '') !== ''
            || ! empty($this->hobbies) || ! empty($this->sports) || ! empty($this->languages) || $this->hope;
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    // 大頭照誰看得到：通過審核的，登入會員都看得到；審核中的只有本人和管理員
    public function photoVisibleTo(?User $viewer): bool
    {
        return $this->imageVisibleTo('photo', $viewer);
    }

    public function coverVisibleTo(?User $viewer): bool
    {
        return $this->imageVisibleTo('cover', $viewer);
    }

    // $kind：photo（大頭照）或 cover（個人化封面）
    public function imageVisibleTo(string $kind, ?User $viewer): bool
    {
        $path = $this->{$kind . '_path'};
        $status = $this->{$kind . '_status'};
        if (! $path || ! $viewer) {
            return false;
        }
        if (! $viewer->is_admin && $viewer->id !== $this->user_id && in_array((int) $this->user_id, $viewer->blockRelatedIds(), true)) {
            return false; // 封鎖（任一方）就看不到照片；管理員審核不受影響
        }
        if (! $viewer->is_admin && $viewer->id !== $this->user_id && ! $this->user->isVisibleToOthers()) {
            return false; // 暫停／註銷／久未登入關閉的帳號，別人看不到照片
        }

        return $status === 'approved'
            || ($status === 'pending' && ($viewer->id === $this->user_id || $viewer->is_admin));
    }

    // 畫面上用教會習慣的稱呼
    public function genderLabel(): string
    {
        return ['男' => '弟兄', '女' => '姊妹'][$this->gender] ?? '';
    }

    // 照「實際年齡」篩（跟卡片上顯示的 age() 同一個算法：有生日就算到今天滿幾歲，只有出生年就用今年減出生年）：
    // 認識朋友、心情日記牆的好友推薦、歡迎新朋友共用。
    // 2026-12-01 熊叔叔：條件設 50 歲卻出現 54 歲 →「年齡不需要 5 歲一格，按限制處理」。原本只比出生年、而且上下限放寬到 5 歲一格。
    public function scopeAgeBetween(\Illuminate\Database\Eloquent\Builder $q, ?int $min, ?int $max): \Illuminate\Database\Eloquent\Builder
    {
        $t = today();
        [$y, $m, $d] = [$t->year, $t->month, $t->day];
        // 今年生日「還沒到」的人（要有填月、日）：實際年齡比「今年減出生年」少 1
        $notYet = fn ($w) => $w->whereNotNull('birth_month')->whereNotNull('birth_day')
            ->where(fn ($b) => $b->where('birth_month', '>', $m)->orWhere(fn ($c) => $c->where('birth_month', $m)->where('birth_day', '>', $d)));
        $passedOrUnknown = fn ($w) => $w->whereNull('birth_month')->orWhereNull('birth_day')
            ->orWhere('birth_month', '<', $m)->orWhere(fn ($c) => $c->where('birth_month', $m)->where('birth_day', '<=', $d));

        return $q
            // 至少 $min 歲：出生年更早的一定滿了；剛好差 $min 年的，要生日過了（或沒填生日）才算
            ->when($min, fn ($w) => $w->where(fn ($a) => $a->where('birth_year', '<', $y - $min)
                ->orWhere(fn ($e) => $e->where('birth_year', $y - $min)->where($passedOrUnknown))))
            // 最多 $max 歲：出生年更晚的一定沒超過；差 $max + 1 年的，生日還沒到（實際還是 $max 歲）才算
            ->when($max, fn ($w) => $w->where(fn ($a) => $a->where('birth_year', '>=', $y - $max)
                ->orWhere(fn ($e) => $e->where('birth_year', $y - $max - 1)->where($notYet))));
    }

    // 交友條件 → 篩選用的值（認識朋友列表、首頁好友推薦、歡迎新朋友共用）。
    // 年齡：照會員填的數字，不放寬（熊叔叔 2026-12-01「年齡不需要 5 歲一格，按限制處理」；下限最低 18）。
    // 原本放寬到 5 歲一格是怕用 31～31 歲試出別人的出生年；11/6 起卡片和檔案本來就顯示實際年齡，這個顧慮不存在了。
    // 生日的月日仍然不公開：用年齡條件最多只能知道「今年生日過了沒」，跟卡片上的年齡透露的一樣多。
    // 身高、體重還是放寬：別人的身高體重不公開，條件放寬到 5 公分／5 公斤一格，設成 170～170 試不出別人的身高（11/5）。
    // 想認識：2026-11-05 熊叔叔「直接從個人檔案先判斷，預設就是選擇異性」——沒有存過明確的性別，就配個人資料性別的異性。
    public static function preferenceFilter(?self $p): array
    {
        $min = $p?->pref_age_min;
        $max = $p?->pref_age_max;
        $down = fn (?int $v) => $v ? intdiv($v, 5) * 5 : null;
        $up = fn (?int $v) => $v ? intdiv($v, 5) * 5 + 4 : null;

        return [
            'gender' => in_array($p?->pref_gender, ['男', '女'], true) ? $p->pref_gender : (['男' => '女', '女' => '男'][$p?->gender ?? ''] ?? null),
            'place' => ($p?->pref_place ?? '') !== '' ? $p->pref_place : null,
            'age_min' => $min ? max(18, (int) $min) : null,
            'age_max' => $max ? (int) $max : null,
            'marital' => ($p?->pref_marital ?? '') !== '' ? $p->pref_marital : null,
            'faith' => ($p?->pref_faith ?? '') !== '' ? $p->pref_faith : null,
            'height_min' => $down($p?->pref_height_min),
            'height_max' => $up($p?->pref_height_max),
            'weight_min' => $down($p?->pref_weight_min),
            'weight_max' => $up($p?->pref_weight_max),
            'has_photo' => (bool) $p?->pref_has_photo,
        ];
    }

    // 會員自己填過任何一項交友條件（不算照性別自動配的異性）：認識朋友「還沒設」的判斷用
    public function hasExplicitPreferences(): bool
    {
        foreach (['pref_gender', 'pref_place', 'pref_marital', 'pref_faith'] as $k) {
            if ((string) $this->{$k} !== '') {
                return true;
            }
        }
        foreach (['pref_age_min', 'pref_age_max', 'pref_height_min', 'pref_height_max', 'pref_weight_min', 'pref_weight_max'] as $k) {
            if ($this->{$k} !== null) {
                return true;
            }
        }
        if ($this->pref_has_photo) {
            return true;
        }

        return false;
    }

    // 交友條件「設過了」：按過存檔（preferences_saved_at），或舊資料沒有存檔時間但條件有填（舊站匯入的 hope_* 轉過來的）。
    // 認識朋友（MemberController）和提醒條（Onboarding::missing）共用這個判斷（小布 12/23 審查）。
    // 開通流程的「交友條件按過存檔」不用這個，只看 preferences_saved_at（Onboarding::completeAfterPreferences）
    public function hasSetPreferences(): bool
    {
        return $this->preferences_saved_at !== null || $this->hasExplicitPreferences();
    }

    // 沒結婚的：已婚（管理員設的，例如見證通過的夫妻）不出現在認識朋友、好友推薦、歡迎新朋友
    // （熊叔叔 11/2「甲 不出現」；11/12「沒有討論區了社群會員意義不大」選「乙 已婚自動不出現在搜尋」）。檔案、日記照常看得到
    public function scopeUnmarried(\Illuminate\Database\Eloquent\Builder $q): \Illuminate\Database\Eloquent\Builder
    {
        return $q->whereNotIn('marital', \App\Support\ProfileOptions::MARITAL_ADMIN);
    }

    // 符合某人交友條件的個人檔案（$pref 是「看的人」的 profile）
    public function scopeMatchesPreferences(\Illuminate\Database\Eloquent\Builder $q, ?self $pref): \Illuminate\Database\Eloquent\Builder
    {
        $f = self::preferenceFilter($pref);

        return $q->when($f['gender'], fn ($w, $g) => $w->where('gender', $g))
            ->when($f['place'], fn ($w, $pl) => $w->where('live_place', $pl))
            ->when($f['marital'], fn ($w, $m) => $w->where('marital', $m))
            ->when($f['faith'], fn ($w, $v) => $w->where('faith', $v))
            ->when($f['height_min'], fn ($w, $v) => $w->where('height', '>=', $v))
            ->when($f['height_max'], fn ($w, $v) => $w->where('height', '<=', $v))
            ->when($f['weight_min'], fn ($w, $v) => $w->where('weight', '>=', $v))
            ->when($f['weight_max'], fn ($w, $v) => $w->where('weight', '<=', $v))
            // 只認識有大頭照的人（熊叔叔 11/30）：要「通過審核」的大頭照，審核中、被退的別人也看不到，不算
            ->when($f['has_photo'], fn ($w) => $w->whereNotNull('photo_path')->where('photo_path', '<>', '')->where('photo_status', 'approved'))
            ->ageBetween($f['age_min'], $f['age_max']);
    }

    // scopeMatchesPreferences 的記憶體版（新朋友配對通知一次比上萬位會員用，不必每人查一次資料庫）。
    // $f 是 preferenceFilter() 的結果；規則要跟上面的 scope 一模一樣（NewcomerMatchMailTest 有比對兩邊結果的測試）。
    // SQL 的 NULL 比什麼都不成立：沒填的欄位遇到有設的條件一律不符合。
    public static function passesFilter(self $c, array $f): bool
    {
        foreach (['gender' => 'gender', 'place' => 'live_place', 'marital' => 'marital', 'faith' => 'faith'] as $k => $col) {
            if ($f[$k] && ($c->{$col} === null || (string) $c->{$col} !== (string) $f[$k])) {
                return false;
            }
        }
        foreach (['height', 'weight'] as $col) {
            $v = $c->{$col};
            if (($f[$col . '_min'] || $f[$col . '_max']) && $v === null) {
                return false;
            }
            if (($f[$col . '_min'] && $v < $f[$col . '_min']) || ($f[$col . '_max'] && $v > $f[$col . '_max'])) {
                return false;
            }
        }
        if ($f['has_photo'] && ((string) $c->photo_path === '' || $c->photo_status !== 'approved')) {
            return false;
        }
        if ($f['age_min'] || $f['age_max']) {
            $age = $c->age();
            if ($age === null || ($f['age_min'] && $age < $f['age_min']) || ($f['age_max'] && $age > $f['age_max'])) {
                return false;
            }
        }

        return true;
    }

    // 實際年齡（熊叔叔 11/6「個人檔案年齡是真實年齡，不是範圍」；原本只顯示 5 歲一格的年齡層）。
    // 有生日就算到今天滿幾歲，只有出生年就用今年減出生年。生日本身還是不公開（10/29「3A」）
    public function age(): ?int
    {
        if (! $this->birth_year) {
            return null;
        }
        $today = today();
        $age = $today->year - $this->birth_year;
        if ($this->birth_month && $this->birth_day
            && [$today->month, $today->day] < [(int) $this->birth_month, (int) $this->birth_day]) {
            $age--;
        }

        return $age;
    }

    public function ageLabel(): ?string
    {
        $age = $this->age();

        return $age === null ? null : $age . ' 歲';
    }
}
