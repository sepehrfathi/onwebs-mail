<?php $title = 'دامنه‌ها'; ?>
<div class="page">
  <div class="page-head"><h1>دامنه‌های ایمیل</h1>
    <div class="stats"><span><?= fa_num(count($domains)) ?> دامنه</span><span><?= fa_num($totals['mb']) ?> صندوق</span><span><?= fa_num($totals['al']) ?> فوروارد</span><span><?= fa_size((int)$totals['used']) ?> مصرف</span></div></div>
  <table class="table">
    <thead><tr><th>دامنه</th><th>صندوق‌ها</th><th>فضا (تخصیص / سقف)</th><th>مصرف</th><th>مدیران</th><th>وضعیت</th></tr></thead>
    <tbody>
    <?php foreach ($domains as $d): ?>
      <tr class="rowlink">
        <td><a class="ltr strong" href="/admin/domain?id=<?= (int)$d['id'] ?>"><?= h($d['name']) ?></a><?= $d['note'] !== '' ? '<div class="muted small">' . h($d['note']) . '</div>' : '' ?></td>
        <td><?= fa_num($d['mailboxes']) ?><?= (int)$d['max_mailboxes'] ? ' / ' . fa_num($d['max_mailboxes']) : '' ?></td>
        <td><?= fa_mb((int)$d['allocated_mb']) ?> / <?= fa_mb((int)$d['max_quota_mb']) ?></td>
        <td><?= fa_size((int)$d['used_bytes']) ?></td>
        <td><?= fa_num($d['admins']) ?></td>
        <td><?= $d['active'] ? '<span class="pill pill-ok">فعال</span>' : '<span class="pill pill-off">غیرفعال</span>' ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>

  <section class="card">
    <h2><?= icon('plus') ?> افزودن دامنه‌ی جدید</h2>
    <form method="post" action="/admin/domains" class="form">
      <?= csrf_field() ?>
      <label class="field"><span>نام دامنه</span><input type="text" name="name" required class="ltr" placeholder="example.ir" autocapitalize="off" spellcheck="false"></label>
      <?php $dl = ['max_mailboxes' => 10, 'max_quota_mb' => 10240, 'default_quota_mb' => 1024, 'max_aliases' => 20, 'note' => '']; require __DIR__ . '/_limits_fields.php'; ?>
      <p class="muted small">⚠️ با افزودن دامنه، ایمیل‌هایی که سایت‌های همین سرور به این دامنه می‌فرستند دیگر به سرویس ایمیل قبلی‌اش نمی‌رود و همین‌جا تحویل داده می‌شود. اول صندوق‌ها را بسازید، بعد رکورد MX را عوض کنید.</p>
      <button class="btn btn-primary" type="submit">افزودن دامنه</button>
    </form>
  </section>
</div>
