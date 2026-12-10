<?php
$title = $m['email'];
$q = (int)$m['quota_mb']; $pct = $q > 0 ? min(100, (int)round($used * 100 / ($q * 1048576))) : 0;
$fwDest = $fw ? array_values(array_filter(explode(',', $fw['destination']), fn($x) => $x !== $m['email'])) : [];
$fwKeep = $fw ? in_array($m['email'], explode(',', $fw['destination']), true) : true;
?>
<div class="page">
  <p class="crumbs"><a href="/admin/domain?id=<?= (int)$d['id'] ?>" class="ltr"><?= h($d['name']) ?></a> › صندوق</p>
  <div class="page-head"><h1 class="ltr"><?= h($m['email']) ?></h1>
    <div class="stats"><span><?= $m['active'] ? 'فعال' : 'غیرفعال' ?></span><span>مصرف <?= fa_size($used) ?> از <?= fa_mb($q) ?></span><span>آخرین ورود: <?= $m['last_login_at'] ? h(fa_date($m['last_login_at'])) : '—' ?></span></div></div>
  <div class="mini-quota wide<?= $pct >= 90 ? ' quota-full' : '' ?>"><div class="quota-bar"><span class="w<?= (int)(round($pct / 5) * 5) ?>"></span></div></div>

  <div class="cards2">
  <section class="card">
    <h2>مشخصات و حجم</h2>
    <form method="post" action="/admin/mailbox" class="form">
      <?= csrf_field() ?><input type="hidden" name="op" value="update"><input type="hidden" name="id" value="<?= (int)$m['id'] ?>">
      <label class="field"><span>نام</span><input type="text" name="name" value="<?= h($m['name']) ?>" maxlength="100" dir="auto"></label>
      <label class="field"><span>حجم (مگابایت)</span><input type="number" name="quota_mb" min="<?= (int)$d['max_quota_mb'] > 0 ? 1 : 0 ?>" value="<?= $q ?>" class="ltr"><small><?= (int)$d['max_quota_mb'] > 0 ? 'سقف کل دامنه: ' . fa_mb((int)$d['max_quota_mb']) : '۰ = نامحدود' ?></small></label>
      <label class="switch"><input type="checkbox" name="active" value="1" <?= $m['active'] ? 'checked' : '' ?>><span>صندوق فعال است</span></label>
      <button class="btn btn-primary" type="submit">ذخیره</button>
    </form>
  </section>
  <section class="card">
    <h2>رمز عبور</h2>
    <form method="post" action="/admin/mailbox" class="form" autocomplete="off">
      <?= csrf_field() ?><input type="hidden" name="op" value="password"><input type="hidden" name="id" value="<?= (int)$m['id'] ?>">
      <label class="field"><span>رمز جدید (خالی = ساخت خودکار)</span><input type="text" name="password" class="ltr" autocomplete="off"></label>
      <p class="muted small">آخرین تغییر: <?= $m['password_changed_at'] ? h(fa_date($m['password_changed_at'])) : '—' ?>. بعد از تغییر، همه‌ی دستگاه‌های متصل قطع می‌شوند.</p>
      <button class="btn" type="submit" data-confirm="رمز این صندوق عوض شود؟">تغییر رمز</button>
    </form>
  </section>
  <section class="card">
    <h2>فوروارد</h2>
    <form method="post" action="/admin/mailbox" class="form">
      <?= csrf_field() ?><input type="hidden" name="op" value="forward"><input type="hidden" name="id" value="<?= (int)$m['id'] ?>">
      <label class="field"><span>فوروارد به (خالی = خاموش)</span><input type="text" name="dest" value="<?= h(implode(', ', $fwDest)) ?>" class="ltr" placeholder="other@example.com"></label>
      <label class="switch"><input type="checkbox" name="keep" value="1" <?= $fwKeep ? 'checked' : '' ?>><span>یک نسخه هم در همین صندوق بماند</span></label>
      <button class="btn btn-primary" type="submit">ذخیره</button>
    </form>
  </section>
  <section class="card">
    <h2>پاسخ خودکار</h2>
    <?php $vm = $m; $vaction = '/admin/mailbox'; $vhidden = ['op' => 'vacation', 'id' => (int)$m['id']]; require __DIR__ . '/_vacation_form.php'; ?>
  </section>
  </div>
  <section class="card danger-zone">
    <h2>حذف صندوق</h2>
    <p class="small">صندوق و فوروارد آن حذف می‌شود؛ نامه‌ها ۳۰ روز روی سرور می‌ماند و بعد پاک می‌شود.</p>
    <form method="post" action="/admin/mailbox" class="inline-form">
      <?= csrf_field() ?><input type="hidden" name="op" value="delete"><input type="hidden" name="id" value="<?= (int)$m['id'] ?>">
      <input type="text" name="confirm" class="ltr" placeholder="<?= h($m['email']) ?>" required autocomplete="off">
      <button class="btn btn-danger" data-confirm="صندوق <?= h($m['email']) ?> حذف شود؟">حذف صندوق</button>
    </form>
  </section>
</div>
