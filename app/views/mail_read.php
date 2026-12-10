<?php
$title = $subject !== '' ? $subject : '(بدون موضوع)';
$flagged = in_array('\\flagged', $flags, true);
$addr = function (array $l): string {
    return implode('، ', array_map(fn($a) => ($a['name'] !== '' ? '<span dir="auto">' . h($a['name']) . '</span> ' : '') . '<span class="ltr addr">&lt;' . h($a['email']) . '&gt;</span>', $l));
};
$frameUrl = url('/mail/frame', ['f' => $folder, 'uid' => $uid, 'img' => $showImages ? '1' : '']);
?>
<div class="toolbar">
  <a class="tb-btn" href="<?= h(url('/mail', ['f' => $folder])) ?>" title="بازگشت"><?= icon('back') ?><span><?= h(folder_label($folder)) ?></span></a>
  <a class="tb-btn" href="<?= h(url('/compose', ['mode' => 'reply', 'f' => $folder, 'uid' => $uid])) ?>"><?= icon('reply') ?><span>پاسخ</span></a>
  <a class="tb-btn" href="<?= h(url('/compose', ['mode' => 'replyall', 'f' => $folder, 'uid' => $uid])) ?>"><?= icon('replyall') ?><span>پاسخ به همه</span></a>
  <a class="tb-btn" href="<?= h(url('/compose', ['mode' => 'forward', 'f' => $folder, 'uid' => $uid])) ?>"><?= icon('forward') ?><span>بازارسال</span></a>
  <form method="post" action="/mail/act" class="tb-group">
    <?= csrf_field() ?><input type="hidden" name="f" value="<?= h($folder) ?>"><input type="hidden" name="uids[]" value="<?= (int)$uid ?>"><input type="hidden" name="back" value="read">
    <button class="tb-btn" name="act" value="<?= $flagged ? 'unflag' : 'flag' ?>" title="ستاره"><span class="flag<?= $flagged ? ' on' : '' ?>"><?= icon('star') ?></span></button>
    <button class="tb-btn" name="act" value="unread" title="علامت نخوانده"><?= icon('dot') ?><span>نخوانده</span></button>
    <?php if ($folder === 'Junk'): ?><button class="tb-btn" name="act" value="notspam"><?= icon('inbox') ?><span>هرزنامه نیست</span></button>
    <?php elseif (!in_array($folder, ['Sent', 'Trash'], true)): ?><button class="tb-btn" name="act" value="spam"><?= icon('spam') ?><span>هرزنامه</span></button><?php endif; ?>
    <button class="tb-btn tb-danger" name="act" value="delete" <?= $folder === 'Trash' ? 'data-confirm="این نامه برای همیشه پاک شود؟"' : '' ?>><?= icon('trash') ?><span>حذف</span></button>
    <span class="tb-move">
      <select name="to" aria-label="انتقال به"><option value="">انتقال به…</option>
        <?php foreach ($folders as $f): if ($f['name'] === $folder || $f['name'] === 'Drafts') continue; ?><option value="<?= h($f['name']) ?>"><?= h(folder_label($f['name'])) ?></option><?php endforeach; ?>
      </select><button class="tb-btn" name="act" value="move">انتقال</button>
    </span>
  </form>
</div>
<article class="reader">
  <h1 class="subject" dir="auto"><?= h($title) ?></h1>
  <div class="headers">
    <div class="hrow"><span class="hlabel">از</span><span><?= $addr($from) ?></span><span class="hdate"><?= h(fa_date($date)) ?></span></div>
    <?php if ($to): ?><div class="hrow"><span class="hlabel">به</span><span><?= $addr($to) ?></span></div><?php endif; ?>
    <?php if ($cc): ?><div class="hrow"><span class="hlabel">رونوشت</span><span><?= $addr($cc) ?></span></div><?php endif; ?>
    <?php if ($replyTo && strtolower($replyTo[0]['email']) !== strtolower($from[0]['email'] ?? '')): ?><div class="hrow"><span class="hlabel">پاسخ به</span><span><?= $addr($replyTo) ?></span></div><?php endif; ?>
  </div>
  <?php if ($hasHtml && $remote && !$showImages): ?>
    <div class="notice">برای حفظ حریم خصوصی، تصاویر خارجی این نامه نمایش داده نشد. <a href="<?= h(url('/mail/read', ['f' => $folder, 'uid' => $uid, 'img' => '1'])) ?>">نمایش تصاویر</a></div>
  <?php endif; ?>
  <?php if ($hasHtml): ?>
    <iframe class="mailframe" src="<?= h($frameUrl) ?>" sandbox="allow-same-origin allow-popups allow-popups-to-escape-sandbox allow-top-navigation-by-user-activation" title="متن نامه" data-autoheight></iframe>
  <?php else: ?>
    <div class="plainbody" dir="auto"><?= preg_replace('~(https?://[^\s<>"\']+)~i', '<a href="$1" target="_blank" rel="noopener noreferrer nofollow">$1</a>', h($text)) ?></div>
  <?php endif; ?>
  <?php if ($attachments): ?>
    <div class="atts">
      <div class="atts-title"><?= icon('clip') ?> <?= fa_num(count($attachments)) ?> پیوست</div>
      <?php foreach ($attachments as $p): $nm = $p['name'] !== '' ? $p['name'] : ($p['type'] === 'message/rfc822' ? 'نامه‌ی پیوست.eml' : 'پیوست ' . $p['id']); ?>
        <a class="att" href="<?= h(url('/mail/att', ['f' => $folder, 'uid' => $uid, 'part' => $p['id']])) ?>">
          <?= icon('download') ?><span class="att-name" dir="auto"><?= h($nm) ?></span><span class="muted small"><?= fa_size(strlen(Mime::decodeBody($p))) ?></span></a>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
  <div class="reader-foot small"><a href="<?= h(url('/mail/source', ['f' => $folder, 'uid' => $uid])) ?>">دریافت فایل اصلی نامه (.eml)</a></div>
</article>
