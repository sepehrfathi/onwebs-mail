<?php $sup = ($a['role'] ?? '') === 'super'; ?>
<!DOCTYPE html>
<html lang="fa" dir="rtl">
<head>
<?php require __DIR__ . '/_head.php'; ?>
<title><?= h(($title ?? '') !== '' ? $title . ' — ' . brand('admin_product') : brand('admin_product')) ?></title>
</head>
<body class="app admin">
<header class="topbar">
  <button type="button" class="icon-btn only-mobile" data-toggle-sidebar aria-label="منو"><?= icon('menu') ?></button>
  <a class="brand" href="/admin"><img src="<?= h(asset('brand/logo-mark.webp')) ?>" alt="" width="32" height="32"><span><?= h(brand('admin_product')) ?></span></a>
  <span class="role-pill"><?= $sup ? 'مدیر کل' : 'مدیر دامنه‌ی <span class="ltr">' . h($a['domain']) . '</span>' ?></span>
  <div class="tb-spacer"></div>
  <div class="user-menu">
    <details>
      <summary class="avatar"><?= h(mb_strtoupper(mb_substr($a['name'] ?: $a['username'], 0, 1))) ?></summary>
      <div class="menu">
        <div class="menu-head"><strong><?= h($a['name'] ?: 'حساب مدیریت') ?></strong><span class="ltr small muted"><?= h($a['username']) ?></span></div>
        <a href="/admin/account"><?= icon('key') ?> رمز و حساب من</a>
        <a href="/login"><?= icon('mail') ?> وب‌میل</a>
        <form method="post" action="/admin/logout"><?= csrf_field() ?><button type="submit"><?= icon('logout') ?> خروج</button></form>
      </div>
    </details>
  </div>
</header>
<div class="shell">
  <aside class="sidebar" id="sidebar">
    <nav class="folders">
      <?php if ($sup): ?>
        <a class="folder<?= ($nav ?? '') === 'domains' ? ' active' : '' ?>" href="/admin"><?= icon('globe') ?><span class="fname">دامنه‌ها</span></a>
        <a class="folder<?= ($nav ?? '') === 'admins' ? ' active' : '' ?>" href="/admin/admins"><?= icon('users') ?><span class="fname">مدیران</span></a>
        <a class="folder<?= ($nav ?? '') === 'log' ? ' active' : '' ?>" href="/admin/log"><?= icon('list') ?><span class="fname">گزارش رویدادها</span></a>
      <?php else: $did = (int)$a['domain_id']; $t = $tab ?? ''; ?>
        <a class="folder<?= ($nav ?? '') === 'domain' && in_array($t, ['mailboxes', ''], true) ? ' active' : '' ?>" href="/admin/domain?id=<?= $did ?>"><?= icon('mail') ?><span class="fname">صندوق‌ها</span></a>
        <a class="folder<?= $t === 'aliases' ? ' active' : '' ?>" href="/admin/domain?id=<?= $did ?>&amp;tab=aliases"><?= icon('forward') ?><span class="fname">فوروارد و نشانی‌ها</span></a>
        <a class="folder<?= $t === 'dns' ? ' active' : '' ?>" href="/admin/domain?id=<?= $did ?>&amp;tab=dns"><?= icon('globe') ?><span class="fname">تنظیمات DNS</span></a>
        <a class="folder<?= $t === 'log' ? ' active' : '' ?>" href="/admin/domain?id=<?= $did ?>&amp;tab=log"><?= icon('list') ?><span class="fname">گزارش رویدادها</span></a>
      <?php endif; ?>
      <a class="folder<?= ($nav ?? '') === 'account' ? ' active' : '' ?>" href="/admin/account"><?= icon('key') ?><span class="fname">حساب من</span></a>
    </nav>
    <div class="side-foot small muted"><?= h(brand('company')) ?><br><span class="ltr">v<?= APP_VERSION ?></span></div>
  </aside>
  <div class="scrim only-mobile" data-toggle-sidebar></div>
  <main class="content">
    <?php require __DIR__ . '/_flash.php'; ?>
    <?= $content ?>
  </main>
</div>
</body>
</html>
