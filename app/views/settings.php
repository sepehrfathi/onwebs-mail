<?php $title = 'تنظیمات'; $tabs = ['profile' => 'نام و امضا', 'password' => 'تغییر رمز', 'vacation' => 'پاسخ خودکار', 'clients' => 'تنظیم در گوشی/Outlook']; if (!isset($tabs[$tab])) $tab = 'profile'; ?>
<div class="page">
  <h1>تنظیمات <span class="muted small ltr"><?= h($mb['email']) ?></span></h1>
  <nav class="tabs"><?php foreach ($tabs as $k => $l): ?><a href="/settings?tab=<?= $k ?>" class="<?= $tab === $k ? 'active' : '' ?>"><?= h($l) ?></a><?php endforeach; ?></nav>
  <section class="card">
  <?php if ($tab === 'profile'): ?>
    <form method="post" action="/settings" class="form">
      <?= csrf_field() ?><input type="hidden" name="section" value="profile">
      <label class="field"><span>نام نمایشی (در نامه‌های ارسالی)</span><input type="text" name="name" value="<?= h($mb['name']) ?>" maxlength="100" dir="auto"></label>
      <label class="field"><span>امضا</span><textarea name="signature" rows="4" maxlength="2000" dir="auto"><?= h((string)$mb['signature']) ?></textarea></label>
      <button class="btn btn-primary" type="submit">ذخیره</button>
    </form>
  <?php elseif ($tab === 'password'): ?>
    <form method="post" action="/settings" class="form" autocomplete="off">
      <?= csrf_field() ?><input type="hidden" name="section" value="password">
      <label class="field"><span>رمز فعلی</span><input type="password" name="current" required class="ltr" autocomplete="current-password"></label>
      <label class="field"><span>رمز جدید</span><input type="password" name="new" required minlength="8" class="ltr" autocomplete="new-password"></label>
      <label class="field"><span>تکرار رمز جدید</span><input type="password" name="new2" required minlength="8" class="ltr" autocomplete="new-password"></label>
      <p class="muted small">دست‌کم ۸ نویسه، ترکیب حروف و عدد. بعد از تغییر، برنامه‌های ایمیل گوشی و کامپیوتر باید رمز جدید را بگیرند.</p>
      <button class="btn btn-primary" type="submit">تغییر رمز</button>
    </form>
  <?php elseif ($tab === 'vacation'): $vm = $mb; $vaction = '/settings'; $vhidden = ['section' => 'vacation']; require __DIR__ . '/_vacation_form.php'; ?>
  <?php else: $hst = (string)cfg('mail_host'); ?>
    <p>برای استفاده از این ایمیل در برنامه‌هایی مثل Gmail گوشی، Outlook یا Thunderbird این مقادیر را وارد کنید:</p>
    <table class="table kv">
      <tr><th>نام کاربری</th><td class="ltr"><?= h($mb['email']) ?></td></tr>
      <tr><th>رمز</th><td>همان رمز ورود به وب‌میل</td></tr>
      <tr><th>سرور دریافت (IMAP)</th><td class="ltr"><?= h($hst) ?> — port 993 — SSL/TLS</td></tr>
      <tr><th>سرور دریافت (POP3)</th><td class="ltr"><?= h($hst) ?> — port 995 — SSL/TLS</td></tr>
      <tr><th>سرور ارسال (SMTP)</th><td class="ltr"><?= h($hst) ?> — port 465 SSL/TLS یا 587 STARTTLS — با احراز هویت</td></tr>
    </table>
  <?php endif; ?>
  </section>
</div>
