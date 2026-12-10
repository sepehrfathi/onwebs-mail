<?php foreach (take_flashes() as [$t, $m]): ?>
  <div class="flash flash-<?= h($t) ?>" role="status"><span><?= h($m) ?></span><button type="button" class="flash-x" data-dismiss aria-label="بستن"><?= icon('x') ?></button></div>
<?php endforeach; ?>
<?php if (!empty($_SESSION['show_secret'])): $sec = $_SESSION['show_secret']; unset($_SESSION['show_secret']); ?>
  <?php if (!empty($sec['password'])): ?>
  <div class="secret" role="alert">
    <div class="secret-title"><?= icon('key') ?> رمز ساخته‌شده — فقط همین یک بار نمایش داده می‌شود</div>
    <div class="secret-row"><span>نام کاربری:</span> <code class="ltr" data-copy><?= h($sec['email']) ?></code></div>
    <div class="secret-row"><span>رمز:</span> <code class="ltr" data-copy><?= h($sec['password']) ?></code></div>
    <div class="muted small">برای کپی روی هر مورد بزنید. این رمز جایی ذخیره نمی‌شود؛ آن را امن به صاحبش برسانید.</div>
  </div>
  <?php endif; ?>
<?php endif; ?>
