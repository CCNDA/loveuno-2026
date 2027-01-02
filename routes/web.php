<?php

use App\Http\Controllers\Admin\PhotoReviewController;
use App\Http\Controllers\AlbumController;
use App\Http\Controllers\Admin\ReportReviewController;
use App\Http\Controllers\Admin\VerificationReviewController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\PasswordResetController;
use App\Http\Controllers\Auth\PhoneVerifyController;
use App\Http\Controllers\Auth\RegisterController;
use App\Http\Controllers\Auth\VerifyEmailController;
use App\Http\Controllers\BlockController;
use App\Http\Controllers\CenterController;
use App\Http\Controllers\DiaryController;
use App\Http\Controllers\DiaryInteractionController;
use App\Http\Controllers\DiaryWriteController;
use App\Http\Controllers\EmailChangeController;
use App\Http\Controllers\FriendController;
use App\Http\Controllers\GiftController;
use App\Http\Controllers\LoveHistoryController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\MemberController;
use App\Http\Controllers\NoteController;
use App\Http\Controllers\PhotoController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\PushController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\VerificationController;
use Illuminate\Support\Facades\Route;

// 沒登入：介紹頁；登入後：日記牆（好友推薦＋日記卡片）
Route::get('/', HomeController::class)->name('home');

// 台灣聖經網單一登入（D-10）。GET ?tbt= 在 HomeController 接（vm05 loveuno.jsp 用 GET 302；同名限流 tbt-entry）。
// 表單（POST / 與 POST /auth/taiwanbible）在 bootstrap/app.php，不在 web 群組：先回中轉頁，再由本站自己送到 /auth/taiwanbible/enter。
Route::get('/auth/taiwanbible', [\App\Http\Controllers\Auth\TaiwanBibleController::class, 'entry'])->middleware('throttle:30,1,tbt-entry')->name('taiwanbible.entry');
Route::post('/auth/taiwanbible/enter', [\App\Http\Controllers\Auth\TaiwanBibleController::class, 'enter'])->middleware('throttle:30,1,tbt-entry')->name('taiwanbible.enter');
Route::get('/auth/taiwanbible/bind', [\App\Http\Controllers\Auth\TaiwanBibleController::class, 'bind'])->name('taiwanbible.bind');
Route::post('/center/account/taiwanbible/unlink', [\App\Http\Controllers\Auth\TaiwanBibleController::class, 'unlink'])->middleware(['auth', 'throttle:10,1,tbt-unlink'])->name('taiwanbible.unlink');

Route::view('/rules', 'rules')->name('rules');
// sitemap.xml、robots.txt（小秘 12/21 SEO 檢查）：照 APP_URL 指網域，所以用程式產生、不放 public/ 靜態檔
Route::get('/sitemap.xml', [\App\Http\Controllers\SitemapController::class, 'sitemap'])->name('sitemap');
Route::get('/robots.txt', [\App\Http\Controllers\SitemapController::class, 'robots'])->name('robots');
// 公開頁（設計稿 PageAbout、PageFaq、PageWebsitePolicy、隱私權政策、PageContactUs）
Route::view('/about', 'pages.about')->name('about');
Route::view('/faq', 'pages.faq')->name('faq');
Route::view('/terms', 'pages.terms')->name('terms');
Route::view('/privacy', 'pages.privacy')->name('privacy');
Route::get('/contact', [\App\Http\Controllers\PageController::class, 'contact'])->name('contact');
// 愛諾園現況（熊叔叔 12/20：前台只放數字；數字每天排程算好，見 App\Services\SiteStats）
Route::get('/stats', [\App\Http\Controllers\PageController::class, 'stats'])->name('stats');
// 回報問題／建議（熊叔叔 11/2 TG fb-A）：沒登入也能送——登入頁、註冊、錯誤頁是最常卡住的地方（兩面審查 11/2）。
// 一小時 30 則（登入的照會員、沒登入的照 IP）：小布、小霏照檢測表逐項回報也夠用
Route::get('/feedback', [\App\Http\Controllers\FeedbackController::class, 'create'])->name('feedback.create');
Route::post('/feedback', [\App\Http\Controllers\FeedbackController::class, 'store'])->middleware('throttle:30,60,feedback')->middleware('once')->name('feedback.store');
Route::post('/contact', [\App\Http\Controllers\PageController::class, 'storeContact'])->middleware('throttle:5,60,contact')->middleware('once')->name('contact.store');
// 站務公告、愛的見證（不用登入）
Route::get('/news', [\App\Http\Controllers\AnnouncementController::class, 'index'])->name('news.index');
Route::get('/news/{announcement}', [\App\Http\Controllers\AnnouncementController::class, 'show'])->whereNumber('announcement')->name('news.show');
Route::get('/love-stories', [\App\Http\Controllers\LoveStoryController::class, 'index'])->name('love-stories.index');
Route::get('/love-stories/{story}', [\App\Http\Controllers\LoveStoryController::class, 'show'])->whereNumber('story')->name('love-stories.show');
Route::get('/love-stories/{story}/photo', [\App\Http\Controllers\LoveStoryController::class, 'photo'])->whereNumber('story')->name('love-stories.photo');
// 職業 Email 認證信的連結（不用登入；確認碼對了才算）
Route::get('/verify/job/{verification}/{token}', [VerificationController::class, 'showConfirmJob'])
    ->whereNumber('verification')->middleware('throttle:20,60,verify-job-confirm')->name('verify.job.confirm');
Route::post('/verify/job/{verification}/{token}', [VerificationController::class, 'confirmJob'])
    ->whereNumber('verification')->middleware('throttle:20,60,verify-job-confirm')->name('verify.job.confirm.store');

// 繁／简切換：存在 session；回上一頁只回本站（不跟著外站的 Referer 走）
Route::get('/script/{script}', function (\Illuminate\Http\Request $request, string $script) {
    $request->session()->put('script', $script);
    $back = (string) $request->headers->get('referer');
    $sameSite = $back !== '' && parse_url($back, PHP_URL_HOST) === $request->getHost();

    return redirect($sameSite ? $back : '/');
})->whereIn('script', ['hans', 'hant'])->name('script');

Route::middleware('guest')->group(function () {
    Route::get('/login', [LoginController::class, 'show'])->name('login');
    Route::post('/login', [LoginController::class, 'store'])->name('login.store');

    // 忘記密碼：不放在 registration.open 裡面，註冊關著也要能重設
    Route::get('/forgot-password', [PasswordResetController::class, 'request'])->name('password.request');
    Route::post('/forgot-password', [PasswordResetController::class, 'email'])->middleware('throttle:5,10,password-forgot')->name('password.email');
    Route::get('/reset-password/{token}', [PasswordResetController::class, 'edit'])->name('password.reset');
    Route::post('/reset-password', [PasswordResetController::class, 'update'])->middleware('throttle:10,10,password-reset')->name('password.update');
});

// 註冊：config loveuno.registration_open 沒打開就 404，登入與否都一樣（11/8 展示版不開放）
Route::middleware('registration.open')->group(function () {
    Route::middleware('guest')->group(function () {
        Route::get('/register', [RegisterController::class, 'show'])->name('register');
        Route::post('/register', [RegisterController::class, 'store'])->middleware('throttle:register')->name('register.store');
    });
    Route::get('/register/sent', [RegisterController::class, 'sent'])->name('register.sent');
    Route::post('/register/resend', [RegisterController::class, 'resend'])->middleware('throttle:3,10,register-resend')->name('register.resend');
});

// 驗證信裡的連結：不用登入，靠簽章（60 分鐘）＋email hash
Route::get('/email/verify/{id}/{hash}', [VerifyEmailController::class, 'verify'])
    ->middleware(['signed', 'throttle:6,1,verify-link'])->name('verification.verify');

Route::middleware('auth')->group(function () {
    Route::post('/logout', [LoginController::class, 'destroy'])->name('logout');
    // 已登入但還沒驗證
    Route::get('/email/verify', [VerifyEmailController::class, 'notice'])->name('verification.notice');
    Route::post('/email/verification-notification', [VerifyEmailController::class, 'send'])
        ->middleware('throttle:3,10,verify-resend')->name('verification.send');
    // 改 Email：退信的人 email 會變回未驗證，在驗證頁也要能改，所以只要登入（要密碼＋新信箱確認信，不會因此變寬鬆）
    Route::post('/center/email', [EmailChangeController::class, 'request'])->middleware('throttle:10,60,email-change')->name('email.change');
    Route::get('/email/change/{user}/{hash}', [EmailChangeController::class, 'confirm'])->whereNumber('user')->middleware('signed')->name('email.change.confirm');
});

// 個人檔案與日記都要登入、email 已驗證才能看（舊站 2026-10-28 起也是要登入）
// auth.session：換密碼後其他裝置的 session 會失效（logoutOtherDevices 要配這個才有用）
// 手機認證：電郵驗證好了、手機還沒驗證的人來這裡
// POST /push/peek（推播內容不靠登入）不開 session，註冊在 bootstrap/app.php 的 then:

Route::middleware(['auth', 'auth.session', 'verified'])->group(function () {
    Route::get('/phone/verify', [PhoneVerifyController::class, 'show'])->name('phone.notice');
    Route::post('/phone/send', [PhoneVerifyController::class, 'send'])->middleware('throttle:10,60,phone-send')->name('phone.send');
    Route::post('/phone/verify', [PhoneVerifyController::class, 'verify'])->middleware('throttle:20,60,phone-verify')->name('phone.verify');
    Route::post('/phone/reset', [PhoneVerifyController::class, 'reset'])->name('phone.reset');
});

Route::middleware(['auth', 'auth.session', 'verified', 'phone.verified', 'profile.completed'])->group(function () {
    // 舊帳號檔案沒填齊的提醒條「關掉」：這次登入不再出現（熊叔叔 12/21 甲）
    Route::post('/me/nudge/dismiss', function (\Illuminate\Http\Request $request) {
        $request->session()->put('profile_nudge_off', true);

        return back();
    })->name('profile.nudge.dismiss');
    Route::get('/me', [MemberController::class, 'me'])->name('me');
    Route::get('/love-stories/new', [\App\Http\Controllers\LoveStoryController::class, 'create'])->name('love-stories.create');
    Route::post('/love-stories', [\App\Http\Controllers\LoveStoryController::class, 'store'])->middleware('throttle:5,1440,love-story')->middleware('once')->name('love-stories.store');
    Route::get('/me/edit', [ProfileController::class, 'edit'])->name('profile.edit');

    // 限流的第三個參數是名稱：沒有名稱時，同一個人所有限流共用同一個計數（Laravel 用 user id 當 key），
// 存檔幾次就會把換密碼也擋掉（兩面審查 10/29 發現）。
// 傳紙條（一對一；同一人 10 分鐘最多寄 30 張）
    Route::get('/notes', [NoteController::class, 'index'])->name('notes.index');
    Route::get('/notes/{user}', [NoteController::class, 'show'])->whereNumber('user')->name('notes.show');
    Route::post('/notes/{user}', [NoteController::class, 'store'])->whereNumber('user')->middleware('throttle:30,10,note-send')->middleware('once')->name('notes.store');
    Route::get('/notes/thread/{note}', [NoteController::class, 'thread'])->whereNumber('note')->name('notes.thread'); // 12/2 討論串：一個主題一頁
    Route::post('/notes/delete', [NoteController::class, 'destroy'])->middleware('throttle:30,1')->name('notes.destroy'); // 熊叔叔 11/6 勾選刪除（只刪自己這邊）

    // 會員中心（帳號管理／個人檔案／愛積點／交友條件）
    Route::redirect('/center', '/center/account');
    Route::get('/center/account', [CenterController::class, 'account'])->name('center.account');
    Route::put('/center/password', [CenterController::class, 'updatePassword'])->middleware('throttle:5,10,password-change')->name('center.password');
    Route::get('/center/points', [CenterController::class, 'points'])->name('center.points');
    // 帳號設定（設計稿 PageMemberSettings）
    Route::patch('/center/settings/fields', [SettingsController::class, 'patch'])->middleware('throttle:120,1,autosave')->name('settings.patch'); // 即時存檔
    Route::put('/center/settings', [SettingsController::class, 'update'])->middleware('throttle:30,60,settings-save')->name('settings.update');
    Route::get('/center/network', [SettingsController::class, 'network'])->name('settings.network');
    // Web Push（public/js/push.js、public/sw.js）
    Route::post('/push/subscribe', [PushController::class, 'subscribe'])->middleware('throttle:20,60,push-subscribe')->name('push.subscribe');
    Route::post('/push/unsubscribe', [PushController::class, 'unsubscribe'])->name('push.unsubscribe');
    Route::get('/push/summary', [PushController::class, 'summary'])->name('push.summary');
    Route::get('/center/delete', [SettingsController::class, 'confirmDestroy'])->name('settings.delete');
    Route::delete('/center/account', [SettingsController::class, 'destroy'])->middleware('throttle:5,60,account-delete')->name('settings.destroy');
    Route::get('/center/preferences', [CenterController::class, 'preferences'])->name('center.preferences');
    Route::patch('/center/preferences/fields', [CenterController::class, 'patchPreferences'])->middleware('throttle:120,1,autosave')->name('center.preferences.patch');
    Route::put('/center/preferences', [CenterController::class, 'updatePreferences'])->middleware('throttle:30,60,preferences-save')->name('center.preferences.update');
    Route::get('/me/intro', [ProfileController::class, 'editIntro'])->name('profile.intro');
    Route::get('/me/love', [LoveHistoryController::class, 'edit'])->name('profile.love');
    // 身份認證（職業 Email、身分證明文件、教會週報；手機在 PhoneVerifyController）
    Route::get('/me/verify', [VerificationController::class, 'index'])->name('verify.index');
    Route::post('/me/verify/job', [VerificationController::class, 'storeJob'])->middleware('throttle:5,60,verify-job')->name('verify.job');
    Route::post('/me/verify/id', [VerificationController::class, 'storeId'])->middleware('throttle:10,60,verify-upload')->name('verify.id');
    Route::post('/me/verify/church', [VerificationController::class, 'storeChurch'])->middleware('throttle:10,60,verify-upload')->name('verify.church');
    Route::put('/me/love', [LoveHistoryController::class, 'update'])->middleware('throttle:30,60,profile-save')->name('profile.love.update');
    // 個人相簿（最多 9 張，要審核）
    Route::get('/me/album', [AlbumController::class, 'edit'])->name('album.edit');
    Route::post('/me/album', [AlbumController::class, 'store'])->middleware('throttle:20,60,album-upload')->middleware('once')->name('album.store');
    Route::post('/me/cover-preset', [AlbumController::class, 'coverPreset'])->name('cover.preset'); // 個人化封面 10 選 1
    Route::patch('/me/cover-preset/fields', [AlbumController::class, 'patchCoverPreset'])->middleware('throttle:120,1,autosave')->name('cover.preset.patch');
    Route::delete('/me/album/{photo}', [AlbumController::class, 'destroy'])->whereNumber('photo')->name('album.destroy');
    // 讀圖限流（Asana 1220767466375779，熊叔叔 12/19 甲案）：每位會員每分鐘 180 次，跟 photos.show 共用額度（photo-read）
    Route::get('/album/{photo}', [AlbumController::class, 'show'])->whereNumber('photo')->middleware('throttle:180,1,photo-read')->name('album.show');
    // 即時存檔（REST，PATCH 只送改的欄位；熊叔叔 11/5）
    Route::patch('/me/profile/fields', [ProfileController::class, 'patchProfile'])->middleware('throttle:120,1,autosave')->name('profile.patch');
    Route::get('/bible/verse', [ProfileController::class, 'bibleVerse'])->middleware('throttle:120,1,bible')->name('bible.verse'); // 最愛經文自動帶出
    Route::patch('/me/intro/fields', [ProfileController::class, 'patchIntro'])->middleware('throttle:120,1,autosave')->name('profile.intro.patch');
    Route::get('/churches/search', [\App\Http\Controllers\DirectoryChurchController::class, 'search'])->middleware('throttle:120,1')->name('churches.search'); // 自我介紹教會名稱的建議（熊叔叔 11/6 #11）
    Route::put('/me/intro', [ProfileController::class, 'updateIntro'])->middleware('throttle:30,60,profile-save')->name('profile.intro.update');
    Route::put('/me', [ProfileController::class, 'update'])->middleware('throttle:30,60,profile-save')->name('profile.update');
    Route::get('/members', [MemberController::class, 'index'])->name('members.index');
    Route::get('/members/{user}', [MemberController::class, 'show'])->name('members.show');
    // 封鎖（先到確認頁）
    Route::get('/members/{user}/block', [BlockController::class, 'confirm'])->whereNumber('user')->name('blocks.confirm');
    Route::post('/members/{user}/block', [BlockController::class, 'store'])->whereNumber('user')->middleware('throttle:30,60,block')->name('blocks.store');
    Route::delete('/members/{user}/block', [BlockController::class, 'destroy'])->whereNumber('user')->name('blocks.destroy');
    // 送禮物（一次 3 點、同一位會員一天一份；互送＝普通好友）
    Route::get('/gifts', [GiftController::class, 'index'])->name('gifts.index');
    Route::post('/gifts/delete', [GiftController::class, 'destroy'])->middleware('throttle:30,1')->name('gifts.destroy'); // 熊叔叔 11/6 #9 勾選刪除（只刪自己這邊）
    // 約會（Asana 1220005805400335）
    Route::get('/dates', [\App\Http\Controllers\MeetupController::class, 'index'])->name('meetups.index');
    Route::post('/dates/delete', [\App\Http\Controllers\MeetupController::class, 'destroy'])->middleware('throttle:30,1')->name('meetups.destroy'); // 熊叔叔 11/6 #9 勾選刪除（只刪自己這邊）
    Route::get('/dates/{meetup}', [\App\Http\Controllers\MeetupController::class, 'show'])->whereNumber('meetup')->name('meetups.show');
    Route::post('/dates/{meetup}/respond', [\App\Http\Controllers\MeetupController::class, 'respond'])->whereNumber('meetup')->name('meetups.respond');
    Route::post('/dates/{meetup}/cancel', [\App\Http\Controllers\MeetupController::class, 'cancel'])->whereNumber('meetup')->name('meetups.cancel');
    Route::post('/dates/{meetup}/attend', [\App\Http\Controllers\MeetupController::class, 'attend'])->whereNumber('meetup')->name('meetups.attend');
    Route::post('/dates/{meetup}/messages', [\App\Http\Controllers\MeetupController::class, 'storeMessage'])->whereNumber('meetup')->middleware('throttle:30,10,meetup-message')->middleware('once')->name('meetups.messages.store'); // 約會留言板（12/9），次數跟紙條一樣
    Route::get('/members/{user}/date', [\App\Http\Controllers\MeetupController::class, 'create'])->whereNumber('user')->name('meetups.create');
    Route::post('/members/{user}/date', [\App\Http\Controllers\MeetupController::class, 'store'])->whereNumber('user')->middleware('throttle:10,1440,date-send')->middleware('once')->name('meetups.store');
    Route::get('/members/{user}/gift', [GiftController::class, 'create'])->whereNumber('user')->name('gifts.create');
    Route::post('/members/{user}/gift', [GiftController::class, 'store'])->whereNumber('user')->middleware('throttle:90,60,gift-send')->middleware('once')->name('gifts.store'); // 一份禮物要按 2～3 次（確認頁、回去修改），90 次約等於原本的 30 份
    // 好友：我的朋友、解除關係
    Route::get('/friends', [FriendController::class, 'index'])->name('friends.index');
    Route::get('/members/{user}/unfriend', [FriendController::class, 'confirmDestroy'])->whereNumber('user')->name('friends.confirm');
    Route::delete('/members/{user}/friend', [FriendController::class, 'destroy'])->whereNumber('user')->name('friends.destroy');
    // 檢舉（封鎖了也可以檢舉）
    Route::get('/members/{user}/report', [ReportController::class, 'create'])->whereNumber('user')->name('reports.create');
    Route::post('/members/{user}/report', [ReportController::class, 'store'])->whereNumber('user')->middleware('throttle:10,1440,report')->middleware('once')->name('reports.store');
    Route::get('/diaries', [DiaryController::class, 'index'])->name('diaries.index');
    // 寫日記（create 要排在 {diary} 前面）；改、刪只有作者本人
    Route::get('/diaries/create', [DiaryWriteController::class, 'create'])->name('diaries.create');
    // 草稿：寫的時候自動存（即時存檔），只留當天；每人每種一份
    Route::patch('/diaries/draft', [DiaryWriteController::class, 'patchDraft'])->middleware('throttle:240,10,diary-draft')->name('diaries.draft.patch');
    Route::delete('/diaries/draft', [DiaryWriteController::class, 'destroyDraft'])->name('diaries.draft.destroy');
    Route::post('/diaries', [DiaryWriteController::class, 'store'])->middleware('throttle:20,60,diary-create')->middleware('once')->name('diaries.store');
    Route::get('/diaries/{diary}', [DiaryController::class, 'show'])->whereNumber('diary')->name('diaries.show');
    Route::get('/diaries/{diary}/edit', [DiaryWriteController::class, 'edit'])->whereNumber('diary')->name('diaries.edit');
    Route::put('/diaries/{diary}', [DiaryWriteController::class, 'update'])->whereNumber('diary')->middleware('throttle:30,60,diary-update')->name('diaries.update');
    Route::get('/diaries/{diary}/delete', [DiaryWriteController::class, 'confirmDestroy'])->whereNumber('diary')->name('diaries.delete');
    Route::delete('/diaries/{diary}', [DiaryWriteController::class, 'destroy'])->whereNumber('diary')->name('diaries.destroy');

    // 為你禱告（再按一次取消）、留言、附圖
    Route::post('/diaries/{diary}/pray', [DiaryInteractionController::class, 'pray'])->whereNumber('diary')->middleware('throttle:60,10,diary-pray')->name('diaries.pray');
    Route::post('/diaries/{diary}/comments', [DiaryInteractionController::class, 'comment'])->whereNumber('diary')->middleware('throttle:20,10,diary-comment')->middleware('once')->name('diaries.comments.store');
    Route::delete('/diaries/{diary}/comments/{comment}', [DiaryInteractionController::class, 'destroyComment'])->whereNumber(['diary', 'comment'])->name('diaries.comments.destroy');
    // 日記附圖也算讀圖額度（熊叔叔 12/19 晚 TG 第二批 #16「加」；小布 PR #19 審查建議）
    Route::get('/diaries/{diary}/image', [DiaryInteractionController::class, 'image'])->whereNumber('diary')->middleware('throttle:180,1,photo-read')->name('diaries.image');

    // 大頭照（上傳要審核；檔案經過 PhotoController 檢查權限才送出）
    Route::get('/me/photo', [PhotoController::class, 'edit'])->defaults('kind', 'photo')->name('photo.edit');
    Route::post('/me/photo', [PhotoController::class, 'update'])->defaults('kind', 'photo')->middleware('throttle:10,60,photo-upload')->name('photo.update');
    Route::delete('/me/photo', [PhotoController::class, 'destroy'])->defaults('kind', 'photo')->name('photo.destroy');
    Route::get('/photos/{user}', [PhotoController::class, 'show'])->defaults('kind', 'photo')->middleware('throttle:180,1,photo-read')->name('photos.show');
    // 個人化封面改成「個人相簿」裡 10 選 1（cover.preset）；自己上傳封面 11/5 熊叔叔「自己上傳拿掉」
    Route::redirect('/me/cover', '/me/album#cover-title');

    // 管理員
    Route::middleware('admin')->prefix('admin')->group(function () {
        Route::get('/', [\App\Http\Controllers\Admin\DashboardController::class, 'index'])->name('admin.home');
        Route::get('/photos', [PhotoReviewController::class, 'index'])->name('admin.photos');
        Route::post('/photos/{profile}', [PhotoReviewController::class, 'decide'])->name('admin.photos.decide');
        Route::get('/verifications', [VerificationReviewController::class, 'index'])->name('admin.verifications');
        Route::post('/verifications/{verification}', [VerificationReviewController::class, 'decide'])->whereNumber('verification')->name('admin.verifications.decide');
        Route::get('/verifications/{verification}/photo', [VerificationReviewController::class, 'photo'])->whereNumber('verification')->name('admin.verifications.photo');
        Route::get('/contacts', [\App\Http\Controllers\Admin\ContactReviewController::class, 'index'])->name('admin.contacts');
        Route::post('/contacts/{message}', [\App\Http\Controllers\Admin\ContactReviewController::class, 'handle'])->whereNumber('message')->name('admin.contacts.handle');
        Route::post('/contacts/{message}/reply', [\App\Http\Controllers\Admin\ContactReviewController::class, 'reply'])->whereNumber('message')->middleware('throttle:60,60,admin-contact-reply')->middleware('once')->name('admin.contacts.reply');
        Route::get('/news', [\App\Http\Controllers\Admin\AnnouncementAdminController::class, 'index'])->name('admin.news');
        Route::get('/news/new', [\App\Http\Controllers\Admin\AnnouncementAdminController::class, 'create'])->name('admin.news.create');
        Route::post('/news', [\App\Http\Controllers\Admin\AnnouncementAdminController::class, 'store'])->name('admin.news.store');
        Route::get('/news/{announcement}/edit', [\App\Http\Controllers\Admin\AnnouncementAdminController::class, 'edit'])->whereNumber('announcement')->name('admin.news.edit');
        Route::put('/news/{announcement}', [\App\Http\Controllers\Admin\AnnouncementAdminController::class, 'update'])->whereNumber('announcement')->name('admin.news.update');
        Route::delete('/news/{announcement}', [\App\Http\Controllers\Admin\AnnouncementAdminController::class, 'destroy'])->whereNumber('announcement')->name('admin.news.destroy');
        Route::get('/love-stories', [\App\Http\Controllers\Admin\LoveStoryReviewController::class, 'index'])->name('admin.love-stories');
        Route::post('/love-stories/{story}/focus', [\App\Http\Controllers\Admin\LoveStoryReviewController::class, 'focus'])->whereNumber('story')->name('admin.love-stories.focus');
        Route::post('/love-stories/{story}', [\App\Http\Controllers\Admin\LoveStoryReviewController::class, 'decide'])->whereNumber('story')->name('admin.love-stories.decide');
        Route::get('/dates', [\App\Http\Controllers\Admin\MeetupAdminController::class, 'index'])->name('admin.meetups');
        // 會員搜尋與管理（上線前檢測表 D-02）
        Route::get('/members', [\App\Http\Controllers\Admin\MemberAdminController::class, 'index'])->name('admin.members');
        Route::get('/members/{user}', [\App\Http\Controllers\Admin\MemberAdminController::class, 'show'])->whereNumber('user')->name('admin.members.show');
        Route::post('/members/{user}/suspend', [\App\Http\Controllers\Admin\MemberAdminController::class, 'suspend'])->whereNumber('user')->name('admin.members.suspend');
        Route::post('/members/{user}/unsuspend', [\App\Http\Controllers\Admin\MemberAdminController::class, 'unsuspend'])->whereNumber('user')->name('admin.members.unsuspend');
        Route::post('/members/{user}/marital', [\App\Http\Controllers\Admin\MemberAdminController::class, 'marital'])->whereNumber('user')->name('admin.members.marital');
        Route::post('/members/{user}/points', [\App\Http\Controllers\Admin\MemberAdminController::class, 'points'])->whereNumber('user')->name('admin.members.points');
        Route::post('/members/{user}/rename', [\App\Http\Controllers\Admin\MemberAdminController::class, 'rename'])->whereNumber('user')->name('admin.members.rename');
        Route::post('/members/{user}/phone-verify', [\App\Http\Controllers\Admin\MemberAdminController::class, 'phoneVerify'])->whereNumber('user')->name('admin.members.phone-verify');
        Route::post('/members/{user}/role', [\App\Http\Controllers\Admin\MemberAdminController::class, 'role'])->whereNumber('user')->name('admin.members.role');
        Route::post('/members/{user}/notes', [\App\Http\Controllers\Admin\MemberAdminController::class, 'note'])->whereNumber('user')->name('admin.members.notes'); // 內部備註：只有新增
        Route::post('/members/{user}/delete', [\App\Http\Controllers\Admin\MemberAdminController::class, 'destroy'])->whereNumber('user')->name('admin.members.delete');
        Route::get('/stats', [\App\Http\Controllers\Admin\StatsController::class, 'index'])->name('admin.stats');
        Route::get('/feedback', [\App\Http\Controllers\Admin\FeedbackAdminController::class, 'index'])->name('admin.feedback');
        Route::get('/feedback/export', [\App\Http\Controllers\Admin\FeedbackAdminController::class, 'export'])->name('admin.feedback.export');
        Route::post('/feedback/{feedback}/status', [\App\Http\Controllers\Admin\FeedbackAdminController::class, 'status'])->whereNumber('feedback')->name('admin.feedback.status');
        Route::get('/feedback/{feedback}/screenshot', [\App\Http\Controllers\Admin\FeedbackAdminController::class, 'screenshot'])->whereNumber('feedback')->name('admin.feedback.screenshot');
        Route::post('/feedback/{feedback}/reply', [\App\Http\Controllers\Admin\FeedbackAdminController::class, 'reply'])->whereNumber('feedback')->middleware('throttle:60,60,admin-feedback-reply')->middleware('once')->name('admin.feedback.reply');
        Route::get('/reports', [ReportReviewController::class, 'index'])->name('admin.reports');
        // D-03：日記／代禱／留言的隱藏、恢復、刪除
        Route::get('/content', [\App\Http\Controllers\Admin\ContentAdminController::class, 'index'])->name('admin.content');
        Route::post('/content/diaries/{diary}/{op}', [\App\Http\Controllers\Admin\ContentAdminController::class, 'diary'])->whereNumber('diary')->whereIn('op', ['hide', 'unhide', 'delete'])->name('admin.content.diary');
        Route::post('/content/comments/{comment}/{op}', [\App\Http\Controllers\Admin\ContentAdminController::class, 'comment'])->whereNumber('comment')->whereIn('op', ['hide', 'unhide', 'delete'])->name('admin.content.comment');
        Route::post('/reports/{report}/close', [ReportReviewController::class, 'close'])->whereNumber('report')->name('admin.reports.close');
        Route::get('/reports/{report}/screenshot', [ReportReviewController::class, 'screenshot'])->whereNumber('report')->name('admin.reports.screenshot');
    });
});

// 沒有任何路由對得上的網址：照樣走 web 中介層（session、登入狀態）再回 404。
// 不加這條的話，Laravel 對「找不到路由」不會跑 session，404 頁拿不到登入狀態，
// 已登入的人會看到「登入／註冊」的頁首，像被登出（小布 2026-11-14 回報）。一定要放在最後。
// 用 any：POST 等其他方法打到不存在的網址也要是 404（只寫 Route::fallback 只收 GET，POST 會變 405）。
// 拿掉 CSRF 檢查：這條什麼都不做只回 404，不拿掉的話沒帶 token 的 POST 會變 419「頁面過期」。
Route::any('{fallbackPlaceholder}', fn () => abort(404))
    ->where('fallbackPlaceholder', '.*')
    ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class])
    ->fallback();
