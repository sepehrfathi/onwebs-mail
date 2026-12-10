<?php $title = 'ورود به ایمیل'; ?>
<h1 class="auth-title">ورود به ایمیل</h1>
<form method="post" action="/login" class="form" autocomplete="on">
  <?= csrf_field() ?>
  <label class="field"><span>نشانی ایمیل</span>
    <input type="email" name="email" class="ltr" required autofocus autocomplete="username" inputmode="email" placeholder="name@example.ir" value="<?= h($email) ?>"></label>
  <label class="field"><span>رمز عبور</span>
    <input type="password" name="password" class="ltr" required autocomplete="current-password"></label>
  <button class="btn btn-primary btn-block" type="submit">ورود</button>
</form>
<p class="auth-alt">مدیر دامنه هستید؟ <a href="/admin/login">ورود به پنل مدیریت</a></p>
