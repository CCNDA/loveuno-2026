<h2>改用另一個信箱</h2>
<form method="POST" action="{{ route('email.change') }}">
    @csrf
    <p><label for="new_email">新的電子郵件</label><br>
        <input type="email" id="new_email" name="new_email" value="{{ old('new_email') }}" maxlength="100" required autocomplete="email"
            @error('new_email', 'email') aria-invalid="true" aria-describedby="new_email_error" @enderror></p>
    @error('new_email', 'email')<p class="error" id="new_email_error">{{ $message }}</p>@enderror
    <p><label for="current_password">目前的密碼</label><br>
        <input type="password" id="current_password" name="current_password" required autocomplete="current-password"
            @error('current_password', 'email') aria-invalid="true" aria-describedby="current_password_error" @enderror></p>
    @error('current_password', 'email')<p class="error" id="current_password_error">{{ $message }}</p>@enderror
    <button type="submit" class="button">寄確認信到新信箱</button>
</form>
