<!DOCTYPE html>
<html lang="fa" dir="rtl">
<head>
<?php require __DIR__ . '/_head.php'; ?>
<title><?= h(($title ?? '') !== '' ? $title . ' — ' . brand('product') : brand('product')) ?></title>
</head>
<body class="bare">
<main class="auth-wrap">
  <div class="auth-card">
    <div class="auth-brand">
      <img src="<?= h(asset('brand/logo-mark.webp')) ?>" alt="" class="auth-logo" width="56" height="56">
      <div>
        <div class="auth-product"><?= h(brand('product')) ?></div>
        <div class="auth-company"><?= h(brand('company')) ?></div>
      </div>
    </div>
    <?php require __DIR__ . '/_flash.php'; ?>
    <?= $content ?>
  </div>
  <footer class="auth-foot"><?= h(brand('footer')) ?></footer>
</main>
</body>
</html>
