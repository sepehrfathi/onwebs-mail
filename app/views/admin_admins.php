<?php $title = 'مدیران'; ?>
<div class="page">
  <h1>مدیران پنل</h1>
  <table class="table">
    <thead><tr><th>نام کاربری</th><th>نقش</th><th>نام</th><th>آخرین ورود</th><th>وضعیت</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($admins as $ad): ?>
      <tr>
        <td class="ltr strong"><?= h($ad['username']) ?></td>
        <td><?= $ad['role'] === 'super' ? '<span class="pill">مدیر کل</span>' : 'مدیر <a class="ltr" href="/admin/domain?id=' . (int)$ad['domain_id'] . '">' . h($ad['domain']) . '</a>' ?></td>
        <td dir="auto"><?= h($ad['name']) ?></td>
        <td class="small"><?= $ad['last_login_at'] ? h(fa_date($ad['last_login_at'], true)) : '—' ?></td>
        <td><?= $ad['active'] ? '<span class="pill pill-ok">فعال</span>' : '<span class="pill pill-off">غیرفعال</span>' ?></td>
        <td class="actions"><?php if ((int)$ad['id'] !== (int)$a['id']): ?>
          <?php foreach (['password' => ['رمز جدید', 'رمز جدید ساخته شود؟'], 'toggle' => [$ad['active'] ? 'غیرفعال' : 'فعال', ''], 'delete' => ['حذف', 'این مدیر حذف شود؟']] as $op => [$lbl, $cf]): ?>
          <form method="post" action="/admin/admins"><?= csrf_field() ?><input type="hidden" name="op" value="<?= $op ?>"><input type="hidden" name="id" value="<?= (int)$ad['id'] ?>">
            <button class="btn btn-sm<?= $op === 'delete' ? ' btn-danger' : '' ?>" <?= $cf ? 'data-confirm="' . h($cf) . '"' : '' ?>><?= h($lbl) ?></button></form>
          <?php endforeach; ?>
        <?php else: ?><span class="muted small">شما</span><?php endif; ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <section class="card">
    <h2><?= icon('plus') ?> مدیر جدید</h2>
    <form method="post" action="/admin/admins" class="form">
      <?= csrf_field() ?><input type="hidden" name="op" value="create">
      <div class="grid2">
        <label class="field"><span>نام کاربری</span><input type="text" name="username" required class="ltr" autocapitalize="off" spellcheck="false"></label>
        <label class="field"><span>نام</span><input type="text" name="name" maxlength="100" dir="auto"></label>
        <label class="field"><span>نقش</span><select name="role" data-role-select><option value="domain">مدیر یک دامنه</option><option value="super">مدیر کل (همه‌ی دامنه‌ها)</option></select></label>
        <label class="field" data-domain-field><span>دامنه</span><select name="domain_id"><?php foreach ($domains as $dd): ?><option value="<?= (int)$dd['id'] ?>"><?= h($dd['name']) ?></option><?php endforeach; ?></select></label>
        <label class="field"><span>رمز (خالی = ساخت خودکار)</span><input type="text" name="password" class="ltr" autocomplete="off"></label>
      </div>
      <button class="btn btn-primary" type="submit">ساختن</button>
    </form>
  </section>
</div>
