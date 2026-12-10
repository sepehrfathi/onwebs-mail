<?php /* $dl = domain row or defaults */ ?>
<div class="grid4">
  <label class="field"><span>حداکثر صندوق</span><input type="number" min="0" name="max_mailboxes" value="<?= (int)$dl['max_mailboxes'] ?>" class="ltr"><small>۰ = نامحدود</small></label>
  <label class="field"><span>سقف کل فضا (گیگابایت)</span><input type="number" min="0" step="0.5" name="max_quota_gb" value="<?= h((string)round(((int)$dl['max_quota_mb']) / 1024, 2)) ?>" class="ltr"><small>جمع حجم همه‌ی صندوق‌ها؛ ۰ = نامحدود</small></label>
  <label class="field"><span>حجم پیش‌فرض صندوق (مگابایت)</span><input type="number" min="0" name="default_quota_mb" value="<?= (int)$dl['default_quota_mb'] ?>" class="ltr"></label>
  <label class="field"><span>حداکثر فوروارد/نشانی</span><input type="number" min="0" name="max_aliases" value="<?= (int)$dl['max_aliases'] ?>" class="ltr"><small>۰ = نامحدود</small></label>
</div>
<label class="field"><span>یادداشت (فقط برای مدیر کل)</span><input type="text" name="note" value="<?= h($dl['note']) ?>" maxlength="250"></label>
