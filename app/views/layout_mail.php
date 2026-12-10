<?php $me = $_SESSION['mail'] ?? []; ?>
<!DOCTYPE html>
<html lang="fa" dir="rtl">
<head>
<?php require __DIR__ . '/_head.php'; ?>
<title><?= h(($title ?? '') !== '' ? $title . ' — ' . brand('product') : brand('product')) ?></title>
</head>
<body class="app">
<header class="topbar">
  <button type="button" class="icon-btn only-mobile" data-toggle-sidebar aria-label="منو"><?= icon('menu') ?></button>
  <a class="brand" href="/mail"><img src="<?= h(asset('brand/logo-mark.webp')) ?>" alt="" width="32" height="32"><span><?= h(brand('product')) ?></span></a>
  <form class="search" method="get" action="/mail" role="search">
    <input type="hidden" name="f" value="<?= h($folder ?: 'INBOX') ?>">
    <?= icon('search') ?>
    <input type="search" name="q" value="<?= h($qtext ?? '') ?>" placeholder="جستجو در <?= h(folder_label($folder ?: 'INBOX')) ?>" aria-label="جستجو">
  </form>
  <div class="user-menu">
    <details>
      <summary class="avatar" title="<?= h($me['user'] ?? '') ?>"><?= h(mb_strtoupper(mb_substr(($me['name'] ?? '') ?: ($me['user'] ?? '?'), 0, 1))) ?></summary>
      <div class="menu">
        <div class="menu-head"><strong><?= h(($me['name'] ?? '') ?: 'حساب من') ?></strong><span class="ltr small muted"><?= h($me['user'] ?? '') ?></span></div>
        <a href="/settings"><?= icon('settings') ?> تنظیمات</a>
        <a href="/settings?tab=vacation"><?= icon('reply-auto') ?> پاسخ خودکار</a>
        <a href="/settings?tab=password"><?= icon('key') ?> تغییر رمز</a>
        <form method="post" action="/logout"><?= csrf_field() ?><button type="submit"><?= icon('logout') ?> خروج</button></form>
      </div>
    </details>
  </div>
</header>
<div class="shell">
  <aside class="sidebar" id="sidebar">
    <a class="btn btn-primary btn-compose" href="/compose"><?= icon('pen') ?> نامه‌ی جدید</a>
    <nav class="folders" aria-label="پوشه‌ها">
      <?php foreach ($folders ?? [] as $f): ?>
        <a class="folder<?= $f['name'] === $folder ? ' active' : '' ?>" href="<?= h(url('/mail', ['f' => $f['name']])) ?>">
          <?= icon(folder_icon($f['name'])) ?><span class="fname"><?= h(folder_label($f['name'])) ?></span>
          <?php if ($f['unseen'] > 0 && $f['name'] !== 'Trash'): ?><span class="badge"><?= fa_num($f['unseen']) ?></span><?php elseif ($f['name'] === 'Drafts' && $f['messages'] > 0): ?><span class="count"><?= fa_num($f['messages']) ?></span><?php endif; ?>
        </a>
      <?php endforeach; ?>
      <a class="folder folder-manage" href="/folders"><?= icon('plus') ?><span class="fname">مدیریت پوشه‌ها</span></a>
    </nav>
    <?php if (!empty($quota)): $lim = (int)$quota['limit']; $used = (int)$quota['used']; $pct = $lim > 0 ? min(100, (int)round($used * 100 / $lim)) : 0; ?>
    <div class="quota<?= $pct >= 90 ? ' quota-full' : '' ?>">
      <div class="quota-bar"><span class="w<?= (int)(round($pct / 5) * 5) ?>"></span></div>
      <div class="small muted"><?= fa_size($used) ?> از <?= $lim > 0 ? fa_size($lim) : 'نامحدود' ?><?= $lim > 0 ? ' (' . fa_num($pct) . '٪)' : '' ?></div>
    </div>
    <?php endif; ?>
    <div class="side-foot small muted"><?= h(brand('company')) ?></div>
  </aside>
  <div class="scrim only-mobile" data-toggle-sidebar></div>
  <main class="content">
    <?php require __DIR__ . '/_flash.php'; ?>
    <?= $content ?>
  </main>
</div>
</body>
</html>
