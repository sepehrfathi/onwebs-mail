<?php $title = 'پنل مدیریت ایمیل'; ?>
<h1 class="auth-title">ورود به پنل مدیریت</h1>
<form method="post" action="/admin/login" class="form">
  <?= csrf_field() ?>
  <label class="field"><span>نام کاربری</span>
    <input type="text" name="username" class="ltr" required autofocus autocomplete="username" autocapitalize="off" spellcheck="false"></label>
  <label class="field"><span>رمز عبور</span>
    <input type="password" name="password" class="ltr" required autocomplete="current-password"></label>
  <button class="btn btn-primary btn-block" type="submit">ورود</button>
</form>
<p class="auth-alt"><a href="/login">ورود به ایمیل (وب‌میل)</a></p>
