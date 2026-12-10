<?php
$title = $d['name'];
$sup = is_super($a);
$tabs = ['mailboxes' => 'صندوق‌ها', 'aliases' => 'فوروارد و نشانی‌ها', 'dns' => 'DNS'];
if ($sup) $tabs += ['admins' => 'مدیر دامنه', 'settings' => 'سقف‌ها و تنظیمات'];
$tabs['log'] = 'رویدادها';
$base = '/admin/domain?id=' . (int)$d['id'];
?>
<div class="page">
  <div class="page-head">
    <h1><span class="ltr"><?= h($d['name']) ?></span> <?= $d['active'] ? '' : '<span class="pill pill-off">غیرفعال</span>' ?></h1>
    <div class="stats">
      <span><?= fa_num($st['mailboxes']) ?><?= (int)$d['max_mailboxes'] ? ' از ' . fa_num($d['max_mailboxes']) : '' ?> صندوق</span>
      <span>تخصیص <?= fa_mb((int)$st['allocated_mb']) ?><?= (int)$d['max_quota_mb'] ? ' از ' . fa_mb((int)$d['max_quota_mb']) : '' ?></span>
      <span>مصرف <?= fa_size((int)$st['used_bytes']) ?></span>
      <span><?= fa_num($st['aliases']) ?><?= (int)$d['max_aliases'] ? ' از ' . fa_num($d['max_aliases']) : '' ?> فوروارد</span>
    </div>
  </div>
  <?php if ($sup): ?><nav class="tabs"><?php foreach ($tabs as $k => $l): ?><a href="<?= h($base . '&tab=' . $k) ?>" class="<?= $tab === $k ? 'active' : '' ?>"><?= h($l) ?></a><?php endforeach; ?></nav><?php endif; ?>

<?php if ($tab === 'mailboxes'): ?>
  <div class="table-head">
    <h2>صندوق‌های ایمیل</h2>
    <form method="post" action="/admin/domain"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$d['id'] ?>"><input type="hidden" name="op" value="usage"><button class="btn btn-sm btn-ghost"><?= icon('refresh') ?> به‌روزرسانی مصرف</button></form>
  </div>
  <?php if (!$boxes): ?><div class="empty"><?= icon('mail') ?><p>هنوز صندوقی ساخته نشده است.</p></div><?php else: ?>
  <table class="table">
    <thead><tr><th>نشانی</th><th>نام</th><th>مصرف</th><th>پاسخ خودکار</th><th>آخرین ورود</th><th>وضعیت</th></tr></thead>
    <tbody>
    <?php foreach ($boxes as $m): $q = (int)$m['quota_mb']; $pct = $q > 0 ? min(100, (int)round($m['used'] * 100 / ($q * 1048576))) : 0; ?>
      <tr>
        <td><a class="ltr strong" href="/admin/mailbox?id=<?= (int)$m['id'] ?>"><?= h($m['email']) ?></a></td>
        <td dir="auto"><?= h($m['name']) ?></td>
        <td><div class="mini-quota<?= $pct >= 90 ? ' quota-full' : '' ?>"><div class="quota-bar"><span class="w<?= (int)(round($pct / 5) * 5) ?>"></span></div><span class="small"><?= fa_size((int)$m['used']) ?> / <?= fa_mb($q) ?></span></div></td>
        <td><?= $m['vacation_active'] ? '<span class="pill">روشن</span>' : '<span class="muted">—</span>' ?></td>
        <td class="small"><?= $m['last_login_at'] ? h(fa_date($m['last_login_at'], true)) : '<span class="muted">—</span>' ?></td>
        <td><?= $m['active'] ? '<span class="pill pill-ok">فعال</span>' : '<span class="pill pill-off">غیرفعال</span>' ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
  <section class="card">
    <h2><?= icon('plus') ?> صندوق جدید</h2>
    <form method="post" action="/admin/mailboxes" class="form">
      <?= csrf_field() ?><input type="hidden" name="domain_id" value="<?= (int)$d['id'] ?>">
      <div class="grid2">
        <label class="field"><span>نشانی</span><span class="addr-input ltr"><input type="text" name="local" required pattern="[a-z0-9][a-z0-9._+\-]{0,63}" placeholder="info" autocapitalize="off" spellcheck="false"><b>@<?= h($d['name']) ?></b></span></label>
        <label class="field"><span>نام صاحب صندوق (اختیاری)</span><input type="text" name="name" maxlength="100" dir="auto"></label>
        <label class="field"><span>حجم (مگابایت)</span><input type="number" name="quota_mb" min="<?= (int)$d['max_quota_mb'] > 0 ? 1 : 0 ?>" value="<?= (int)$d['default_quota_mb'] ?>" class="ltr"><small><?= (int)$d['max_quota_mb'] > 0 ? 'باقی‌مانده‌ی قابل تخصیص: ' . fa_mb(max(0, (int)$d['max_quota_mb'] - (int)$st['allocated_mb'])) : '۰ = نامحدود' ?></small></label>
        <label class="field"><span>رمز (خالی = ساخت خودکار رمز قوی)</span><input type="text" name="password" class="ltr" autocomplete="off" minlength="8"></label>
      </div>
      <button class="btn btn-primary" type="submit">ساختن صندوق</button>
    </form>
  </section>

<?php elseif ($tab === 'aliases'): ?>
  <h2>فوروارد و نشانی‌های اضافه</h2>
  <p class="muted small">نامه‌هایی که به «نشانی» فرستاده شود به «مقصدها» تحویل داده می‌شود. مقصد می‌تواند صندوق همین دامنه یا هر ایمیل دیگری باشد. برای فوروارد کردن یک صندوق موجود، به صفحه‌ی همان صندوق بروید.</p>
  <?php if ($aliases): ?>
  <table class="table">
    <thead><tr><th>نشانی</th><th>مقصدها</th><th>فعال</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($aliases as $al): ?>
      <tr>
        <td class="ltr strong"><?= h($al['source']) ?><?= in_array($al['source'], $boxEmails, true) ? ' <span class="pill">صندوق</span>' : '' ?></td>
        <td colspan="2">
          <form method="post" action="/admin/aliases" class="inline-form">
            <?= csrf_field() ?><input type="hidden" name="op" value="update"><input type="hidden" name="id" value="<?= (int)$al['id'] ?>">
            <input type="text" name="dest" value="<?= h(str_replace(',', ', ', $al['destination'])) ?>" class="ltr wide" required>
            <label class="switch small"><input type="checkbox" name="active" value="1" <?= $al['active'] ? 'checked' : '' ?>><span>فعال</span></label>
            <button class="btn btn-sm" type="submit">ذخیره</button>
          </form>
        </td>
        <td><form method="post" action="/admin/aliases"><?= csrf_field() ?><input type="hidden" name="op" value="delete"><input type="hidden" name="id" value="<?= (int)$al['id'] ?>"><button class="btn btn-sm btn-danger" data-confirm="نشانی <?= h($al['source']) ?> حذف شود؟">حذف</button></form></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php else: ?><div class="empty"><?= icon('forward') ?><p>فورواردی تعریف نشده است.</p></div><?php endif; ?>
  <section class="card">
    <h2><?= icon('plus') ?> نشانی / فوروارد جدید</h2>
    <form method="post" action="/admin/aliases" class="form">
      <?= csrf_field() ?><input type="hidden" name="op" value="create"><input type="hidden" name="domain_id" value="<?= (int)$d['id'] ?>">
      <div class="grid2">
        <label class="field"><span>نشانی</span><span class="addr-input ltr"><input type="text" name="local" required placeholder="sales" autocapitalize="off" spellcheck="false"><b>@<?= h($d['name']) ?></b></span></label>
        <label class="field"><span>مقصدها (با ویرگول جدا کنید)</span><input type="text" name="dest" required class="ltr" placeholder="<?= h($boxEmails[0] ?? 'name@example.com') ?>" list="boxlist"></label>
      </div>
      <datalist id="boxlist"><?php foreach ($boxEmails as $e): ?><option value="<?= h($e) ?>"><?php endforeach; ?></datalist>
      <button class="btn btn-primary" type="submit">ساختن</button>
    </form>
  </section>

<?php elseif ($tab === 'dns'): ?>
  <h2>رکوردهای DNS دامنه</h2>
  <p class="muted small">این رکوردها را در پنل DNS دامنه (مثلاً آروان) وارد کنید تا ایمیل‌ها به این سرور برسد و نامه‌های ارسالی در اسپم نرود. روی هر مقدار بزنید تا کپی شود.</p>
  <table class="table dns">
    <thead><tr><th>نوع</th><th>نام</th><th>مقدار</th><th>توضیح</th></tr></thead>
    <tbody>
    <?php foreach ($records as [$type, $name, $val, $note]): ?>
      <tr><td><span class="pill"><?= h($type) ?></span></td><td class="ltr"><code data-copy><?= h($name) ?></code></td><td class="ltr"><code class="wrap" data-copy><?= h($val) ?></code></td><td class="small"><?= h($note) ?></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php if ($sup): ?>
  <form method="post" action="/admin/domain"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$d['id'] ?>"><input type="hidden" name="op" value="dkim"><button class="btn btn-sm btn-ghost"><?= icon('key') ?> ساخت/بررسی دوباره‌ی کلید DKIM</button></form>
  <?php endif; ?>
  <section class="card">
    <h2>تنظیم برنامه‌های ایمیل (Outlook / گوشی)</h2>
    <table class="table kv">
      <tr><th>وب‌میل</th><td class="ltr"><?= h((string)cfg('webmail_url')) ?></td></tr>
      <tr><th>IMAP</th><td class="ltr"><?= h((string)cfg('mail_host')) ?> : 993 (SSL)</td></tr>
      <tr><th>POP3</th><td class="ltr"><?= h((string)cfg('mail_host')) ?> : 995 (SSL)</td></tr>
      <tr><th>SMTP</th><td class="ltr"><?= h((string)cfg('mail_host')) ?> : 465 (SSL) / 587 (STARTTLS)</td></tr>
      <tr><th>نام کاربری</th><td>نشانی کامل ایمیل</td></tr>
    </table>
  </section>

<?php elseif ($tab === 'admins' && $sup): ?>
  <h2>مدیران این دامنه</h2>
  <p class="muted small">مدیر دامنه فقط به صندوق‌ها و فورواردهای همین دامنه دسترسی دارد. آدرس ورودش: <code class="ltr" data-copy><?= h(rtrim((string)cfg('webmail_url'), '/')) ?>/admin</code></p>
  <?php if ($admins): ?>
  <table class="table">
    <thead><tr><th>نام کاربری</th><th>نام</th><th>آخرین ورود</th><th>وضعیت</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($admins as $ad): ?>
      <tr>
        <td class="ltr strong"><?= h($ad['username']) ?></td><td dir="auto"><?= h($ad['name']) ?></td>
        <td class="small"><?= $ad['last_login_at'] ? h(fa_date($ad['last_login_at'], true)) : '—' ?></td>
        <td><?= $ad['active'] ? '<span class="pill pill-ok">فعال</span>' : '<span class="pill pill-off">غیرفعال</span>' ?></td>
        <td class="actions">
          <?php foreach (['password' => ['رمز جدید', 'رمز جدید ساخته شود؟ رمز فعلی دیگر کار نمی‌کند.'], 'toggle' => [$ad['active'] ? 'غیرفعال' : 'فعال', ''], 'delete' => ['حذف', 'این مدیر حذف شود؟']] as $op => [$lbl, $cf]): ?>
          <form method="post" action="/admin/admins"><?= csrf_field() ?><input type="hidden" name="op" value="<?= $op ?>"><input type="hidden" name="id" value="<?= (int)$ad['id'] ?>"><input type="hidden" name="back" value="<?= h($base . '&tab=admins') ?>">
            <button class="btn btn-sm<?= $op === 'delete' ? ' btn-danger' : '' ?>" <?= $cf ? 'data-confirm="' . h($cf) . '"' : '' ?>><?= h($lbl) ?></button></form>
          <?php endforeach; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
  <section class="card">
    <h2><?= icon('plus') ?> مدیر دامنه‌ی جدید</h2>
    <form method="post" action="/admin/admins" class="form">
      <?= csrf_field() ?><input type="hidden" name="op" value="create"><input type="hidden" name="role" value="domain"><input type="hidden" name="domain_id" value="<?= (int)$d['id'] ?>"><input type="hidden" name="back" value="<?= h($base . '&tab=admins') ?>">
      <div class="grid2">
        <label class="field"><span>نام کاربری</span><input type="text" name="username" required class="ltr" value="admin@<?= h($d['name']) ?>" autocapitalize="off" spellcheck="false"></label>
        <label class="field"><span>نام (مثلاً نام شرکت مشتری)</span><input type="text" name="name" maxlength="100" dir="auto"></label>
        <label class="field"><span>رمز (خالی = ساخت خودکار)</span><input type="text" name="password" class="ltr" autocomplete="off"></label>
      </div>
      <button class="btn btn-primary" type="submit">ساختن مدیر</button>
    </form>
  </section>

<?php elseif ($tab === 'settings' && $sup): ?>
  <section class="card">
    <h2>سقف‌ها و وضعیت</h2>
    <form method="post" action="/admin/domain" class="form">
      <?= csrf_field() ?><input type="hidden" name="op" value="update"><input type="hidden" name="id" value="<?= (int)$d['id'] ?>">
      <?php $dl = $d; require __DIR__ . '/_limits_fields.php'; ?>
      <label class="switch"><input type="checkbox" name="active" value="1" <?= $d['active'] ? 'checked' : '' ?>><span>دامنه فعال است (غیرفعال = نامه‌ای پذیرفته نمی‌شود و کسی وارد نمی‌شود)</span></label>
      <button class="btn btn-primary" type="submit">ذخیره</button>
    </form>
  </section>
  <section class="card danger-zone">
    <h2>حذف دامنه</h2>
    <p class="small">همه‌ی صندوق‌ها، فورواردها و مدیران این دامنه حذف می‌شوند. نامه‌ها ۳۰ روز روی سرور می‌مانند و بعد پاک می‌شوند.</p>
    <form method="post" action="/admin/domain" class="inline-form">
      <?= csrf_field() ?><input type="hidden" name="op" value="delete"><input type="hidden" name="id" value="<?= (int)$d['id'] ?>">
      <input type="text" name="confirm" class="ltr" placeholder="<?= h($d['name']) ?>" required autocomplete="off">
      <button class="btn btn-danger" data-confirm="دامنه‌ی <?= h($d['name']) ?> و همه‌ی صندوق‌هایش حذف شود؟">حذف دامنه</button>
    </form>
  </section>

<?php elseif ($tab === 'log'): ?>
  <h2>رویدادهای این دامنه</h2>
  <?php require __DIR__ . '/_log_table.php'; ?>
<?php endif; ?>
</div>
