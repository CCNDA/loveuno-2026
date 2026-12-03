<?php

namespace Tests\Feature;

use App\Models\Profile;
use App\Models\User;
use App\Support\ToSimplified;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ScriptTest extends TestCase
{
    use RefreshDatabase;

    public function test_text_conversion_uses_phrases_and_characters(): void
    {
        $this->assertSame('爱诺园会员', ToSimplified::text('愛諾園會員'));
        $this->assertSame('头发', ToSimplified::text('頭髮')); // 詞：髮→发（不是 發）
        $this->assertSame('出发', ToSimplified::text('出發'));
    }

    public function test_html_keeps_form_values_and_scripts(): void
    {
        $html = '<p>愛諾園</p><input value="繁體暱稱"><textarea name="intro">自我介紹</textarea><script>var a="繁體";</script>';
        $out = ToSimplified::html($html);
        $this->assertStringContainsString('<p>爱诺园</p>', $out);
        $this->assertStringContainsString('value="繁體暱稱"', $out);
        $this->assertStringContainsString('>自我介紹</textarea>', $out);
        $this->assertStringContainsString('var a="繁體";', $out);
    }

    public function test_toggle_switches_whole_page_and_back(): void
    {
        $this->get('/')->assertSee('嚴謹認證')->assertSee('lang="zh-Hant-TW"', false);

        $this->from('/')->get('/script/hans')->assertRedirect('/');
        $this->get('/')->assertSee('严谨认证')->assertSee('lang="zh-Hans"', false)->assertSee('繁體', false);

        $this->get('/script/hant')->assertRedirect();
        $this->get('/')->assertSee('嚴謹認證');
    }

    public function test_bad_value_and_offsite_back_are_ignored(): void
    {
        $this->get('/script/xx')->assertNotFound();
        // 回上一頁只回本站，不跟著外站 Referer 走
        $this->withHeader('Referer', 'https://evil.example/')->get('/script/hans')->assertRedirect('/');
    }

    public function test_ui_terms_only_in_interface_elements(): void
    {
        // 介面元素：換成大陸用詞
        $out = ToSimplified::html('<nav><a href="/login">登入</a><a href="/logout">登出</a></nav><button>儲存設定</button>'
            . '<label data-ui-terms>電子信箱</label><input placeholder="搜尋會員"><table><tr><th>積點</th></tr></table><span data-ui-terms>我的相簿</span>');
        $this->assertStringContainsString('>登录</a>', $out);
        $this->assertStringContainsString('>退出登录</a>', $out); // 登出→退出登录，不會再被「登入」那條改一次
        $this->assertStringContainsString('<button>保存设置</button>', $out);
        $this->assertStringContainsString('<label data-ui-terms>电子邮箱</label>', $out);
        $this->assertStringContainsString('placeholder="搜索会员"', $out);
        $this->assertStringContainsString('<th>积分</th>', $out);
        $this->assertStringContainsString('>我的相册</span>', $out);

        // 會員內容：只轉字、不改詞
        $out = ToSimplified::html('<p class="diary">今天登入網路，看到相簿裡的照片，想封鎖那個人。</p><h2>我的個人檔案</h2>');
        $this->assertStringContainsString('今天登入网路，看到相簿里的照片，想封锁那个人。', $out);
        $this->assertStringContainsString('<h2>我的个人档案</h2>', $out);
    }

    public function test_ui_terms_leave_member_names_in_labels_and_attributes(): void
    {
        // 小布 12/1 審查：label、alt、title、aria-label 常直接帶暱稱或日記標題，沒標 data-ui-terms 的不可以改詞
        $out = ToSimplified::html('<label for="body">寫給 網路小設定</label>'
            . '<img src="/a.jpg" alt="訊息達人 的相簿第 1 張" title="搜尋王">'
            . '<nav class="member-tabs" aria-label="網路小設定 的檔案"><a href="/x" title="封鎖高手">相簿</a></nav>'
            . '<button aria-label="檢舉 訊息達人"><img alt="訊息達人">檢舉</button>');
        $this->assertStringContainsString('<label for="body">写给 网路小设定</label>', $out); // 字轉了、詞沒換
        $this->assertStringContainsString('alt="讯息达人 的相簿第 1 张"', $out);
        $this->assertStringContainsString('title="搜寻王"', $out);
        $this->assertStringContainsString('aria-label="网路小设定 的档案"', $out);
        $this->assertStringContainsString('title="封锁高手"', $out);
        $this->assertStringContainsString('>相册</a>', $out); // nav 裡標籤之間的字照換
        $this->assertStringContainsString('<button aria-label="检举 讯息达人"><img alt="讯息达人">举报</button>', $out);
    }

    public function test_ui_terms_opt_in_covers_own_attributes_only(): void
    {
        // 標了 data-ui-terms：自己的 aria-label／alt 換；裡面別的標籤的屬性不換
        $out = ToSimplified::html('<nav data-ui-terms aria-label="主選單"><a href="/m/1"><img alt="設定達人">個人檔案</a></nav>'
            . '<img data-ui-terms src="/b.jpg" alt="我的相簿第 2 張">');
        $this->assertStringContainsString('aria-label="主菜单"', $out);
        $this->assertStringContainsString('<img alt="设定达人">个人资料</a>', $out);
        $this->assertStringContainsString('alt="我的相册第 2 张"', $out);
    }

    public function test_ui_terms_are_stable_when_applied_twice(): void
    {
        // 同一段字可能被兩條規則各換一次（例如標了 data-ui-terms 的 nav）：換過的結果裡不可以再出現對照表的 key
        $map = ToSimplified::uiMap();
        foreach ($map as $to) {
            $this->assertSame($to, strtr($to, $map), "「{$to}」會被再換一次");
        }
    }

    public function test_ui_terms_skip_elements_marked_no_ui_terms(): void
    {
        // 小布 12/3 退回 0d336d8：按鈕裡報讀用的暱稱、標題、留言內文也會被改詞 → 包在 data-no-ui-terms 裡的整段不改詞
        $out = ToSimplified::html('<button type="submit">解除封鎖<span class="visually-hidden" data-no-ui-terms>：網路小設定</span></button>'
            . '<button>刪掉這則留言<span class="visually-hidden" data-no-ui-terms>（訊息達人：我的相簿設定好了）</span></button>'
            . '<nav><a href="/x">個人檔案</a><span data-no-ui-terms>搜尋王</span></nav>');
        $this->assertStringContainsString('>解除屏蔽<span class="visually-hidden" data-no-ui-terms>：网路小设定</span></button>', $out);
        $this->assertStringContainsString('data-no-ui-terms>（讯息达人：我的相簿设定好了）</span>', $out); // 字轉了、詞沒換
        $this->assertStringContainsString('>个人资料</a><span data-no-ui-terms>搜寻王</span></nav>', $out);
        $this->assertStringNotContainsString("\u{E002}", $out); // 記號都放回去了
    }

    // 跨行掃樣板：button／nav／th／option 整段，去掉內層標籤後看「標籤之間的字」裡的 {{ }}，回傳帶會員欄位的那些。
    // $honourMarker=true：包在 data-no-ui-terms 裡的不算（應該是 0）；false：連包住的也算（陽性對照，證明掃得到）。
    private function memberFieldsInAutoSwappedText(bool $honourMarker): array
    {
        $found = [];
        foreach (\Illuminate\Support\Facades\File::allFiles(resource_path('views')) as $f) {
            $src = $f->getContents();
            preg_match_all('#<(button|nav|th|option)\b[^>]*>.*?</\1>#is', $src, $els, PREG_OFFSET_CAPTURE);
            foreach ($els[0] as [$seg, $pos]) {
                if ($honourMarker) {
                    $seg = preg_replace('#<(\w+)\b[^>]*\bdata-no-ui-terms\b[^>]*>.*?</\1>#is', '', $seg);
                }
                $text = preg_replace('#<[^>]*>#s', "\0", $seg); // 標籤連屬性整個拿掉
                preg_match_all('#\{\{(?!--)(.*?)\}\}|\{!!(.*?)!!\}#s', $text, $dyn);
                foreach ($dyn[0] as $expr) {
                    if (preg_match('#->(name|title|nickname|body|subject|content|intro|reason)\b|Str::limit#', $expr)) {
                        $found[] = $f->getRelativePathname() . ':' . (substr_count($src, "\n", 0, $pos) + 1) . ' ' . trim($expr);
                    }
                }
            }
        }

        return $found;
    }

    public function test_views_keep_member_fields_out_of_auto_swapped_text(): void
    {
        // 會自動改詞的地方（button／nav／th／option 標籤之間的字）不可以直接放會員欄位，要包 data-no-ui-terms
        $this->assertSame([], $this->memberFieldsInAutoSwappedText(true));
        // 陽性對照：不看標記的話，掃描器至少抓得到小布 12/3 列的那 14 處（之後樣板增加只會更多）
        $all = $this->memberFieldsInAutoSwappedText(false);
        $this->assertGreaterThanOrEqual(14, count($all), implode("\n", $all));
    }

    public function test_views_have_no_dynamic_placeholder_and_no_member_fields_in_marked_tags(): void
    {
        // placeholder 一律會改詞、data-ui-terms 標籤的屬性與 label 的字也會：這些地方不可以放會員內容。
        // 以後真的需要動態 placeholder，先確認不是會員寫的字，再來改這個測試。
        $bad = [];
        $member = '#->(name|title|nickname|body|subject|content|intro|reason)\b|Str::limit#';
        foreach (\Illuminate\Support\Facades\File::allFiles(resource_path('views')) as $f) {
            $src = $f->getContents();
            $where = fn (int $pos): string => $f->getRelativePathname() . ':' . (substr_count($src, "\n", 0, $pos) + 1);
            if (preg_match_all('#placeholder="[^"]*\{\{#', $src, $m, PREG_OFFSET_CAPTURE)) {
                foreach ($m[0] as [, $pos]) {
                    $bad[] = $where($pos) . ' 動態 placeholder';
                }
            }
            // 標了 data-ui-terms 的開頭標籤（可以跨行）：屬性裡不可以有會員欄位
            // 樣板的屬性裡會有 {{ $a->b }}：「->」的 > 不是標籤結尾
            preg_match_all('#<\w+\b(?:->|[^>])*\bdata-ui-terms\b(?:->|[^>])*>#s', $src, $tags, PREG_OFFSET_CAPTURE);
            foreach ($tags[0] as [$tag, $pos]) {
                if (preg_match($member, $tag)) {
                    $bad[] = $where($pos) . ' data-ui-terms 的標籤屬性裡有會員欄位';
                }
            }
            // 標了 data-ui-terms 的整個元素（可以跨行）：標籤之間的字不可以有會員欄位，除非包在 data-no-ui-terms 裡
            preg_match_all('#<(\w+)\b[^>]*\bdata-ui-terms\b[^>]*>.*?</\1>#is', $src, $els, PREG_OFFSET_CAPTURE);
            foreach ($els[0] as [$seg, $pos]) {
                $seg = preg_replace('#<(\w+)\b[^>]*\bdata-no-ui-terms\b[^>]*>.*?</\1>#is', '', $seg);
                $text = preg_replace('#<[^>]*>#s', "\0", $seg);
                if (preg_match($member, $text)) {
                    $bad[] = $where($pos) . ' data-ui-terms 的元素裡有會員欄位';
                }
            }
        }
        $this->assertSame([], $bad);
    }

    public function test_ui_terms_keep_form_values(): void
    {
        // 按鈕裡的 value、textarea 照舊不動（保護區比用詞對照先處理）
        $out = ToSimplified::html('<button name="a" value="登入">登入</button><textarea>登入網路</textarea>');
        $this->assertStringContainsString('value="登入"', $out);
        $this->assertStringContainsString('>登录</button>', $out);
        $this->assertStringContainsString('<textarea>登入網路</textarea>', $out);
    }

    public function test_more_protection_cases(): void
    {
        // 私用區字元要用雙引號字串才會變成真的字元
        $out = ToSimplified::html('<option value=繁體>繁體</option><input value=\'單引號\'><p>內容裡有 ' . "\u{E000}0\u{E001}" . ' 這種字</p><textarea>不要動</textarea>');
        $this->assertStringContainsString('value=繁體', $out);
        $this->assertStringContainsString('>繁体</option>', $out);
        $this->assertStringContainsString("value='單引號'", $out);
        $this->assertStringContainsString("\u{E000}0\u{E001}", $out); // 內容裡的私用區字元原樣留著，沒被換成別的區塊
        $this->assertStringContainsString('<textarea>不要動</textarea>', $out);
    }

    public function test_referer_lookalikes_go_home_and_json_untouched(): void
    {
        $host = parse_url(config('app.url'), PHP_URL_HOST) ?: 'localhost';
        foreach (['//evil.example/x', "https://{$host}.evil.example/", 'javascript:alert(1)'] as $ref) {
            $this->withHeader('Referer', $ref)->get('/script/hans')->assertRedirect('/');
        }
    }

    public function test_middleware_leaves_non_html_alone(): void
    {
        $req = \Illuminate\Http\Request::create('/x');
        $session = $this->app['session']->driver();
        $session->put('script', 'hans');
        $req->setLaravelSession($session);
        $mw = new \App\Http\Middleware\ConvertScript;

        $json = $mw->handle($req, fn () => response()->json(['name' => '繁體']));
        $this->assertStringContainsString('\u7e41\u9ad4', $json->getContent()); // JSON 原樣（json_encode 會跳脫成 \u）
        $html = $mw->handle($req, fn () => response('<p>繁體</p>', 200, ['Content-Type' => 'text/html; charset=UTF-8']));
        $this->assertSame('<p>繁体</p>', $html->getContent());
    }

    public function test_editing_in_simplified_mode_does_not_rewrite_stored_text(): void
    {
        $u = User::factory()->create(['name' => '繁體暱稱']);
        Profile::create(['user_id' => $u->id, 'gender' => '女', 'intro' => '我喜歡讀經']);
        $this->actingAs($u)->get('/script/hans');

        $html = $this->actingAs($u)->get('/me/edit')->getContent();
        $this->assertStringContainsString('value="繁體暱稱"', $html);      // 表單值不轉
        $this->assertStringContainsString('个人资料', $html);              // 畫面文字轉了
        $html = $this->actingAs($u)->get('/me/intro')->getContent();
        $this->assertStringContainsString('>我喜歡讀經</textarea>', $html);
        $this->assertStringContainsString('自我介绍', $html);
    }
}
