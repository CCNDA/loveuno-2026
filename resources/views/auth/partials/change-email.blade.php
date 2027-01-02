<h2>改用另一個信箱</h2>
<form method="POST" action="{{ route('email.change') }}" class="form" novalidate>
    @csrf
    <div class="field">
        <label for="new_email">新的電子郵件</label>
        <input type="email" id="new_email" name="new_email" value="{{ old('new_email') }}" maxlength="100" required autocomplete="email"
            @error('new_email', 'email') aria-invalid="true" aria-describedby="new_email_error" @enderror>
        @error('new_email', 'email')<p class="field-error" id="new_email_error">{{ $message }}</p>@enderror
    </div>
    <div class="field">
        <label for="current_password">目前的密碼</label>
        <input type="password" id="current_password" name="current_password" required autocomplete="current-password"
            @error('current_password', 'email') aria-invalid="true" aria-describedby="current_password_error" @enderror>
        @error('current_password', 'email')<p class="field-error" id="current_password_error">{{ $message }}</p>@enderror
    </div>
    <button type="submit" class="button">寄確認信到新信箱</button>
</form>
