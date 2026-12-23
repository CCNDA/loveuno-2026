{{-- 登入／註冊框裡的提示（例：電子郵件驗證好了、密碼重設好了）。layouts.app 在 auth-page 不顯示 session('status')，由這裡接手 --}}
@if (session('status'))
    <p class="notice auth-notice" role="status">{{ session('status') }}</p>
@endif
