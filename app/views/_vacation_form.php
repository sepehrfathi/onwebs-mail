<?php /* expects $vm (mailbox row), $vaction, $vhidden (array) */ ?>
<form method="post" action="<?= h($vaction) ?>" class="form">
  <?= csrf_field() ?>
  <?php foreach ($vhidden as $k => $v): ?><input type="hidden" name="<?= h($k) ?>" value="<?= h((string)$v) ?>"><?php endforeach; ?>
  <label class="switch"><input type="checkbox" name="active" value="1" <?= $vm['vacation_active'] ? 'checked' : '' ?>><span>پاسخ خودکار روشن باشد</span></label>
  <div class="grid2">
    <label class="field"><span>از تاریخ (اختیاری)</span><input type="text" name="start" value="<?= h(jdate_input($vm['vacation_start'])) ?>" placeholder="۱۴۰۵/۰۹/۲۰" inputmode="numeric" class="ltr"></label>
    <label class="field"><span>تا تاریخ (اختیاری)</span><input type="text" name="end" value="<?= h(jdate_input($vm['vacation_end'])) ?>" placeholder="۱۴۰۵/۱۰/۰۵" inputmode="numeric" class="ltr"></label>
  </div>
  <label class="field"><span>موضوع پاسخ</span><input type="text" name="subject" value="<?= h($vm['vacation_subject']) ?>" maxlength="200" placeholder="پاسخ خودکار" dir="auto"></label>
  <label class="field"><span>متن پاسخ</span><textarea name="body" rows="6" maxlength="5000" dir="auto" placeholder="سلام، نامه‌ی شما رسید. تا تاریخ … در دسترس نیستم و پس از بازگشت پاسخ می‌دهم."><?= h((string)$vm['vacation_body']) ?></textarea></label>
  <p class="muted small">به هر فرستنده حداکثر روزی یک بار پاسخ داده می‌شود. به خبرنامه‌ها و پاسخ‌های خودکار دیگر جواب داده نمی‌شود.</p>
  <button class="btn btn-primary" type="submit">ذخیره</button>
</form>
