<?php $labels = ['domain.create' => 'ساخت دامنه', 'domain.update' => 'ویرایش دامنه', 'domain.delete' => 'حذف دامنه', 'mailbox.create' => 'ساخت صندوق', 'mailbox.update' => 'ویرایش صندوق',
 'mailbox.password' => 'تغییر رمز صندوق', 'mailbox.vacation' => 'پاسخ خودکار', 'mailbox.forward' => 'فوروارد صندوق', 'mailbox.delete' => 'حذف صندوق', 'alias.create' => 'ساخت فوروارد',
 'alias.update' => 'ویرایش فوروارد', 'alias.delete' => 'حذف فوروارد', 'admin.create' => 'ساخت مدیر', 'admin.password' => 'رمز جدید مدیر', 'admin.toggle' => 'فعال/غیرفعال مدیر',
 'admin.delete' => 'حذف مدیر', 'admin.login' => 'ورود به پنل', 'admin.own_password' => 'تغییر رمز پنل', 'user.password' => 'تغییر رمز توسط کاربر', 'user.vacation' => 'پاسخ خودکار توسط کاربر', 'denied.domain' => '⚠️ تلاش دسترسی غیرمجاز']; ?>
<?php $showDom = $log && array_key_exists('domain', $log[0]); if (!$log): ?><div class="empty"><?= icon('list') ?><p>رویدادی ثبت نشده است.</p></div><?php else: ?>
<table class="table small">
  <thead><tr><th>زمان</th><th>کاربر</th><th>رویداد</th><th>موضوع</th><?php if ($showDom): ?><th>دامنه</th><?php endif; ?><th>IP</th></tr></thead>
  <tbody>
  <?php foreach ($log as $l): ?>
    <tr><td><?= h(fa_date($l['created_at'], true)) ?></td><td class="ltr"><?= h($l['actor']) ?></td><td><?= h($labels[$l['action']] ?? $l['action']) ?></td>
      <td class="ltr wrap"><?= h($l['target']) ?></td><?php if ($showDom): ?><td class="ltr"><?= h((string)$l['domain']) ?></td><?php endif; ?><td class="ltr"><?= h($l['ip']) ?></td></tr>
  <?php endforeach; ?>
  </tbody>
</table>
<?php endif; ?>
