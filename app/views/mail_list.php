<?php
$title = folder_label($folder);
$isSentLike = in_array($folder, ['Sent', 'Drafts'], true);
$from = $total ? ($page - 1) * PER_PAGE + 1 : 0; $to = min($total, $page * PER_PAGE);
$moveTargets = array_filter($folders, fn($f) => $f['name'] !== $folder && $f['name'] !== 'Drafts');
?>
<form method="post" action="/mail/act" class="listform" id="listform">
  <?= csrf_field() ?>
  <input type="hidden" name="f" value="<?= h($folder) ?>"><input type="hidden" name="p" value="<?= (int)$page ?>"><input type="hidden" name="q" value="<?= h($qtext) ?>">
  <div class="toolbar">
    <label class="chk" title="انتخاب همه"><input type="checkbox" data-check-all></label>
    <div class="tb-group" data-needs-selection>
      <button class="tb-btn" name="act" value="read" title="خوانده شد"><?= icon('eye') ?><span>خوانده</span></button>
      <button class="tb-btn" name="act" value="unread" title="نخوانده"><?= icon('dot') ?><span>نخوانده</span></button>
      <button class="tb-btn" name="act" value="flag" title="ستاره"><?= icon('star') ?></button>
      <?php if ($folder === 'Junk'): ?>
        <button class="tb-btn" name="act" value="notspam"><?= icon('inbox') ?><span>هرزنامه نیست</span></button>
      <?php elseif (!in_array($folder, ['Sent', 'Drafts', 'Trash'], true)): ?>
        <button class="tb-btn" name="act" value="spam" title="هرزنامه"><?= icon('spam') ?><span>هرزنامه</span></button>
      <?php endif; ?>
      <button class="tb-btn tb-danger" name="act" value="delete" <?= $folder === 'Trash' ? 'data-confirm="نامه‌های انتخاب‌شده برای همیشه پاک شوند؟"' : '' ?>><?= icon('trash') ?><span><?= $folder === 'Trash' ? 'پاک کردن' : 'حذف' ?></span></button>
      <span class="tb-move">
        <select name="to" aria-label="انتقال به">
          <option value="">انتقال به…</option>
          <?php foreach ($moveTargets as $f): ?><option value="<?= h($f['name']) ?>"><?= h(folder_label($f['name'])) ?></option><?php endforeach; ?>
        </select>
        <button class="tb-btn" name="act" value="move">انتقال</button>
      </span>
    </div>
    <div class="tb-spacer"></div>
    <a class="tb-btn" href="<?= h(url('/mail', ['f' => $folder, 'q' => $qtext, 'p' => $page])) ?>" title="تازه‌سازی"><?= icon('refresh') ?></a>
    <span class="pager">
      <span class="muted small"><?= $total ? fa_num($from) . '–' . fa_num($to) . ' از ' . fa_num($total) : '' ?></span>
      <?php if ($page > 1): ?><a class="tb-btn" href="<?= h(url('/mail', ['f' => $folder, 'q' => $qtext, 'p' => $page - 1])) ?>" aria-label="قبلی">›</a><?php endif; ?>
      <?php if ($page < $pages): ?><a class="tb-btn" href="<?= h(url('/mail', ['f' => $folder, 'q' => $qtext, 'p' => $page + 1])) ?>" aria-label="بعدی">‹</a><?php endif; ?>
    </span>
  </div>
  <?php if (in_array($folder, ['Trash', 'Junk'], true) && $total > 0 && $qtext === ''): ?>
    <div class="notice">نامه‌های این پوشه را می‌توانید یکجا پاک کنید.
      <button class="link-btn" form="emptyform" data-confirm="همه‌ی نامه‌های «<?= h(folder_label($folder)) ?>» برای همیشه پاک شوند؟">خالی کردن «<?= h(folder_label($folder)) ?>»</button></div>
  <?php endif; ?>
  <?php if ($qtext !== ''): ?><div class="notice">نتیجه‌ی جستجوی «<?= h($qtext) ?>» در <?= h(folder_label($folder)) ?> — <a href="<?= h(url('/mail', ['f' => $folder])) ?>">پاک کردن جستجو</a></div><?php endif; ?>
  <?php if (!$rows): ?>
    <div class="empty"><?= icon(folder_icon($folder)) ?><p><?= $qtext !== '' ? 'نامه‌ای پیدا نشد.' : 'این پوشه خالی است.' ?></p></div>
  <?php else: ?>
  <ul class="msglist">
    <?php foreach ($rows as $r):
      $unread = !in_array('\\seen', $r['flags'], true); $flag = in_array('\\flagged', $r['flags'], true);
      $who = $isSentLike ? $r['to'] : $r['from'];
      $whoText = $who ? ($who[0]['name'] !== '' ? $who[0]['name'] : $who[0]['email']) . (count($who) > 1 ? ' و ' . fa_num(count($who) - 1) . ' نفر دیگر' : '') : '(بدون نام)';
      $href = url($folder === 'Drafts' ? '/compose' : '/mail/read', $folder === 'Drafts' ? ['mode' => 'draft', 'f' => $folder, 'uid' => $r['uid']] : ['f' => $folder, 'uid' => $r['uid']]);
    ?>
    <li class="msg<?= $unread ? ' unread' : '' ?>">
      <label class="chk"><input type="checkbox" name="uids[]" value="<?= (int)$r['uid'] ?>"></label>
      <span class="flag<?= $flag ? ' on' : '' ?>" title="<?= $flag ? 'ستاره‌دار' : '' ?>"><?= icon('star') ?></span>
      <a class="msg-link" href="<?= h($href) ?>">
        <span class="msg-from" dir="auto"><?= $isSentLike ? '<span class="muted">به: </span>' : '' ?><?= h($whoText) ?></span>
        <span class="msg-subj" dir="auto"><?= h($r['subject'] !== '' ? $r['subject'] : '(بدون موضوع)') ?></span>
        <span class="msg-meta"><?= $r['attach'] ? icon('clip') : '' ?><span class="msg-date"><?= h(fa_date($r['date'], true)) ?></span></span>
      </a>
    </li>
    <?php endforeach; ?>
  </ul>
  <?php endif; ?>
</form>
<form id="emptyform" method="post" action="/mail/empty" hidden><?= csrf_field() ?><input type="hidden" name="f" value="<?= h($folder) ?>"></form>
