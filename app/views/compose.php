<?php
$title = match ($form['mode']) { 'reply', 'replyall' => 'پاسخ', 'forward' => 'بازارسال', 'draft' => 'پیش‌نویس', default => 'نامه‌ی جدید' };
$showCc = $form['cc'] !== '' || $form['bcc'] !== '';
?>
<form method="post" action="/compose" enctype="multipart/form-data" class="compose" data-compose>
  <?= csrf_field() ?>
  <?php foreach (['in_reply_to', 'references', 'src_f', 'src_uid', 'draft_uid', 'reply_f', 'reply_uid'] as $k): ?><input type="hidden" name="<?= $k ?>" value="<?= h((string)$form[$k]) ?>"><?php endforeach; ?>
  <div class="compose-head">
    <h1><?= h($title) ?></h1>
    <span class="muted small">از <bdi class="ltr"><?= h($_SESSION['mail']['user'] ?? '') ?></bdi></span>
  </div>
  <label class="crow"><span>به</span><input type="text" name="to" class="ltr" dir="ltr" value="<?= h($form['to']) ?>" placeholder="name@example.com, ..." autocomplete="email" <?= $form['to'] === '' ? 'autofocus' : '' ?>>
    <button type="button" class="link-btn small" data-show-cc <?= $showCc ? 'hidden' : '' ?>>رونوشت / مخفی</button></label>
  <div data-cc <?= $showCc ? '' : 'hidden' ?>>
    <label class="crow"><span>رونوشت</span><input type="text" name="cc" class="ltr" dir="ltr" value="<?= h($form['cc']) ?>"></label>
    <label class="crow"><span>مخفی</span><input type="text" name="bcc" class="ltr" dir="ltr" value="<?= h($form['bcc']) ?>"></label>
  </div>
  <label class="crow"><span>موضوع</span><input type="text" name="subject" dir="auto" value="<?= h($form['subject']) ?>" maxlength="500"></label>
  <textarea name="body" class="cbody" dir="auto" rows="18" <?= $form['to'] !== '' ? 'autofocus' : '' ?>><?= h($form['body']) ?></textarea>
  <div class="catts">
    <?php foreach ($form['src_atts'] as $p): ?>
      <label class="att-keep"><input type="checkbox" name="keep[]" value="<?= h($p['id']) ?>" checked> <?= icon('clip') ?> <span dir="auto"><?= h($p['name'] !== '' ? $p['name'] : 'پیوست ' . $p['id']) ?></span> <span class="muted small"><?= fa_size(strlen(Mime::decodeBody($p))) ?></span></label>
    <?php endforeach; ?>
    <label class="btn btn-ghost file-btn"><?= icon('clip') ?> افزودن پیوست<input type="file" name="files[]" multiple data-files></label>
    <span class="muted small">حداکثر <?= fa_num($maxMb) ?> مگابایت</span>
    <ul class="file-list" data-file-list></ul>
  </div>
  <div class="compose-actions">
    <button class="btn btn-primary" name="action" value="send" type="submit"><?= icon('send') ?> ارسال</button>
    <button class="btn" name="action" value="draft" type="submit" formnovalidate><?= icon('draft') ?> ذخیره‌ی پیش‌نویس</button>
    <a class="btn btn-ghost" href="/mail" data-confirm="از نوشتن این نامه صرف‌نظر می‌کنید؟">انصراف</a>
  </div>
</form>
