<?php $title = 'حساب من'; ?>
<div class="page narrow">
  <h1>حساب مدیریت</h1>
  <section class="card">
    <form method="post" action="/admin/account" class="form" autocomplete="off">
      <?= csrf_field() ?>
      <label class="field"><span>نام کاربری</span><input type="text" value="<?= h($a['username']) ?>" class="ltr" disabled></label>
      <label class="field"><span>نام</span><input type="text" name="name" value="<?= h($a['name']) ?>" maxlength="100" dir="auto"></label>
      <label class="field"><span>رمز فعلی</span><input type="password" name="current" required class="ltr" autocomplete="current-password"></label>
      <label class="field"><span>رمز جدید</span><input type="password" name="new" required minlength="8" class="ltr" autocomplete="new-password"></label>
      <label class="field"><span>تکرار رمز جدید</span><input type="password" name="new2" required minlength="8" class="ltr" autocomplete="new-password"></label>
      <button class="btn btn-primary" type="submit">ذخیره</button>
    </form>
  </section>
</div>
