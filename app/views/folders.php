<?php $title = 'مدیریت پوشه‌ها'; ?>
<div class="page">
  <h1>مدیریت پوشه‌ها</h1>
  <form method="post" action="/folders" class="inline-form">
    <?= csrf_field() ?><input type="hidden" name="op" value="create">
    <input type="text" name="name" required maxlength="60" placeholder="نام پوشه‌ی جدید" dir="auto">
    <button class="btn btn-primary" type="submit"><?= icon('plus') ?> ساختن</button>
  </form>
  <table class="table">
    <thead><tr><th>پوشه</th><th>نامه‌ها</th><th>نخوانده</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($folders as $f): $special = isset(SPECIAL[$f['name']]); ?>
      <tr>
        <td><?= icon(folder_icon($f['name'])) ?> <?= h(folder_label($f['name'])) ?></td>
        <td><?= fa_num($f['messages']) ?></td><td><?= fa_num($f['unseen']) ?></td>
        <td class="actions">
          <?php if (!$special): ?>
          <form method="post" action="/folders" class="inline-form">
            <?= csrf_field() ?><input type="hidden" name="op" value="rename"><input type="hidden" name="folder" value="<?= h($f['name']) ?>">
            <input type="text" name="name" placeholder="نام جدید" maxlength="60" dir="auto"><button class="btn btn-sm" type="submit">تغییر نام</button>
          </form>
          <form method="post" action="/folders" class="inline-form">
            <?= csrf_field() ?><input type="hidden" name="op" value="delete"><input type="hidden" name="folder" value="<?= h($f['name']) ?>">
            <button class="btn btn-sm btn-danger" type="submit" data-confirm="پوشه‌ی «<?= h(folder_label($f['name'])) ?>» و همه‌ی نامه‌هایش حذف شود؟">حذف</button>
          </form>
          <?php else: ?><span class="muted small">پوشه‌ی پیش‌فرض</span><?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
