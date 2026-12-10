<?php
/* Webmail (mailbox users) controllers */
declare(strict_types=1);

const SPECIAL = ['INBOX' => ['صندوق ورودی', 'inbox'], 'Drafts' => ['پیش‌نویس‌ها', 'draft'], 'Sent' => ['ارسال‌شده', 'send'],
    'Junk' => ['هرزنامه', 'spam'], 'Trash' => ['سطل زباله', 'trash']];
const PER_PAGE = 50;

function folder_label(string $raw): string { return SPECIAL[$raw][0] ?? Imap::unutf7($raw); }
function folder_icon(string $raw): string { return SPECIAL[$raw][1] ?? 'folder'; }

function require_mail(): array {
    if (!isset($_SESSION['mail'])) {
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') $_SESSION['after_login'] = $_SERVER['REQUEST_URI'] ?? '/mail';
        redirect('/login');
    }
    return $_SESSION['mail'];
}

/** Logged-in IMAP connection for this request. */
function imap(): Imap {
    static $im = null;
    if ($im) return $im;
    $s = require_mail();
    $pw = unseal_mail_password();
    if ($pw === null) { logout_session('mail'); flash('warn', 'نشست شما به پایان رسید؛ دوباره وارد شوید.'); redirect('/login'); }
    $im = new Imap(cfg('imap.host'), (int)cfg('imap.port'), (bool)cfg('imap.ssl'));
    $im->connect();
    $im->id(client_ip());
    if (!$im->login($s['user'], $pw)) {      // password changed elsewhere / mailbox disabled
        logout_session('mail'); flash('warn', 'دوباره وارد شوید (رمز یا وضعیت صندوق تغییر کرده است).'); redirect('/login');
    }
    register_shutdown_function(fn() => $im->logout());
    return $im;
}

function mail_login(): void {
    if (isset($_SESSION['mail'])) redirect('/mail');
    $email = strtolower(post('email'));
    if (is_post()) {
        $pw = post_raw('password');
        if (login_blocked($email, 'mail')) {
            auth_log('blocked', $email, 'mail');
            flash('error', 'تلاش‌های ناموفق زیاد بود. ۱۵ دقیقه‌ی دیگر دوباره امتحان کنید.');
        } elseif (!valid_email($email) || $pw === '') {
            record_login($email, 'mail', false);
            flash('error', 'نشانی ایمیل یا رمز درست نیست.');
        } else {
            $im = new Imap(cfg('imap.host'), (int)cfg('imap.port'), (bool)cfg('imap.ssl'));
            $ok = false;
            try { $im->connect(); $im->id(client_ip()); $ok = $im->login($email, $pw); } catch (ImapError) { $ok = false; }
            $im->logout();
            record_login($email, 'mail', $ok);
            if ($ok) {
                $mb = q1('SELECT name FROM mailboxes WHERE email=?', [$email]);
                login_session('mail', ['user' => $email, 'pw' => '', 'name' => $mb['name'] ?? '']);
                $_SESSION['mail']['pw'] = seal_mail_password($pw);
                q('UPDATE mailboxes SET last_login_at=NOW() WHERE email=?', [$email]);
                $to = $_SESSION['after_login'] ?? '/mail'; unset($_SESSION['after_login']);
                redirect(str_starts_with($to, '/') && !str_starts_with($to, '//') ? $to : '/mail');
            }
            usleep(random_int(200000, 500000));
            flash('error', 'نشانی ایمیل یا رمز درست نیست.');
        }
        redirect('/login?email=' . rawurlencode($email));
    }
    render('login', ['email' => get('email')], 'bare');
}

function mail_logout(): void {
    if (!is_post()) redirect('/mail');
    logout_session('mail');
    flash('ok', 'از ایمیل خارج شدید.');
    redirect('/login');
}

function cur_folder(): string {
    $f = get('f', post('f', 'INBOX'));
    return $f === '' ? 'INBOX' : $f;
}

function mail_list(): void {
    $im = imap();
    $folder = cur_folder();
    $folders = $im->folders();
    if (!in_array($folder, array_column($folders, 'name'), true)) $folder = 'INBOX';
    $im->select($folder, true);
    $qtext = get('q'); $field = get('in', 'TEXT');
    $criteria = $qtext !== '' ? $im->searchKey($qtext, $field) : 'ALL';
    try { $uids = $im->sortedUids($criteria); } catch (ImapError) { $uids = []; flash('error', 'جستجو انجام نشد.'); }
    $total = count($uids);
    $pages = max(1, (int)ceil($total / PER_PAGE));
    $page = min($pages, max(1, (int)get('p', '1')));
    $slice = array_slice($uids, ($page - 1) * PER_PAGE, PER_PAGE);
    $rows = $im->summaries($slice);
    render('mail_list', compact('folders', 'folder', 'rows', 'total', 'page', 'pages', 'qtext', 'field') + ['quota' => $im->quota()]);
}

function load_message(Imap $im, string $folder, int $uid): array {
    $im->select($folder);
    $m = $im->fetchRaw($uid);
    if (!$m) not_found();
    $p = Mime::parse($m['raw']);
    $b = Mime::bodies($p);
    return ['raw' => $m['raw'], 'flags' => $m['flags'], 'date' => $m['date'], 'parsed' => $p, 'bodies' => $b, 'h' => $p['headers']];
}

function mail_read(): void {
    $im = imap();
    $folder = cur_folder(); $uid = (int)get('uid');
    if ($folder === 'Drafts') redirect(url('/compose', ['mode' => 'draft', 'f' => $folder, 'uid' => $uid]));
    $msg = load_message($im, $folder, $uid);
    if (!in_array('\\seen', $msg['flags'], true)) $im->store([$uid], '+', ['\\Seen']);
    $h = $msg['h'];
    $hasHtml = $msg['bodies']['html'] !== null;
    $remote = false;
    if ($hasHtml) { $san = new Sanitizer(false); $san->clean($msg['bodies']['html']); $remote = $san->blockedRemote; }
    $folders = $im->folders();
    render('mail_read', [
        'folders' => $folders, 'folder' => $folder, 'uid' => $uid, 'quota' => $im->quota(),
        'subject' => Mime::decodeHeader(Mime::headerValue($h, 'subject')),
        'from' => Mime::addressList(Mime::headerValue($h, 'from')),
        'to' => Mime::addressList(Mime::headerValue($h, 'to')),
        'cc' => Mime::addressList(Mime::headerValue($h, 'cc')),
        'replyTo' => Mime::addressList(Mime::headerValue($h, 'reply-to')),
        'date' => strtotime(Mime::headerValue($h, 'date')) ?: $msg['date'],
        'flags' => $msg['flags'], 'hasHtml' => $hasHtml, 'remote' => $remote, 'showImages' => get('img') === '1',
        'text' => $msg['bodies']['text'] ?? '', 'attachments' => $msg['bodies']['attachments'],
    ]);
}

/** Sandboxed HTML body for the iframe */
function mail_frame(): void {
    $im = imap();
    $msg = load_message($im, cur_folder(), (int)get('uid'));
    $allow = get('img') === '1';
    $cid = [];
    $budget = 4 * 1024 * 1024;
    foreach ($msg['bodies']['inline'] as $id => $p) {
        $data = Mime::decodeBody($p);
        if (strlen($data) > $budget || !preg_match('#^image/(png|jpe?g|gif|webp|bmp)$#', $p['type'])) continue;
        $budget -= strlen($data);
        $cid[$id] = 'data:' . $p['type'] . ';base64,' . base64_encode($data);
    }
    $html = (new Sanitizer($allow, $cid))->clean((string)$msg['bodies']['html']);
    $img = $allow ? "img-src data: https: http:" : "img-src data:";
    header("Content-Security-Policy: default-src 'none'; script-src 'none'; style-src 'unsafe-inline'; $img; font-src data:; form-action 'none'; base-uri 'none'; frame-ancestors 'self'");
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: no-referrer');
    header('Cache-Control: no-store, private');
    header('Content-Type: text/html; charset=utf-8');
    echo '<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="referrer" content="no-referrer"><style>body{margin:0;padding:12px 16px;font-family:Vazirmatn,Tahoma,Arial,sans-serif;font-size:14px;line-height:1.7;color:#1f2937;word-wrap:break-word;overflow-wrap:anywhere}img{max-width:100%;height:auto}table{max-width:100%}blockquote{border-inline-start:3px solid #cbd5e1;margin:8px 0;padding-inline-start:12px;color:#475569}</style></head><body dir="auto">'
        . $html . '</body></html>';
}

function safe_filename(string $n, string $fallback = 'attachment'): string {
    $n = trim(preg_replace('/[\x00-\x1f\x7f\/\\\\:*?"<>|]+/u', '_', $n) ?? '');
    return $n === '' ? $fallback : mb_substr($n, 0, 150);
}
function send_download(string $data, string $name, string $type = 'application/octet-stream'): void {
    $ascii = preg_replace('/[^A-Za-z0-9._-]/', '_', $name) ?: 'file';
    header('Content-Type: ' . $type);
    header("Content-Disposition: attachment; filename=\"$ascii\"; filename*=UTF-8''" . rawurlencode($name));
    header('Content-Length: ' . strlen($data));
    header('X-Content-Type-Options: nosniff');
    header("Content-Security-Policy: default-src 'none'; sandbox");
    header('Cache-Control: no-store, private');
    echo $data;
}

function mail_attachment(): void {
    $im = imap();
    $msg = load_message($im, cur_folder(), (int)get('uid'));
    $pid = get('part');
    foreach ($msg['parsed']['parts'] as $p) {
        if ($p['id'] !== $pid) continue;
        $name = safe_filename($p['name'], 'part-' . $pid . ($p['type'] === 'message/rfc822' ? '.eml' : ''));
        send_download(Mime::decodeBody($p), $name);
        return;
    }
    not_found();
}

function mail_source(): void {
    $im = imap();
    $uid = (int)get('uid');
    $msg = load_message($im, cur_folder(), $uid);
    send_download($msg['raw'], 'message-' . $uid . '.eml', 'message/rfc822');
}

function post_uids(): array {
    $u = $_POST['uids'] ?? [];
    if (!is_array($u)) $u = [$u];
    return array_values(array_filter(array_map('intval', $u), fn($x) => $x > 0));
}

function mail_action(): void {
    if (!is_post()) redirect('/mail');
    $im = imap();
    $folder = cur_folder();
    $uids = post_uids();
    $act = post('act');
    $back = post('back') === 'read' && count($uids) === 1 && in_array($act, ['unread', 'flag', 'unflag'], true)
        ? url('/mail/read', ['f' => $folder, 'uid' => $uids[0]]) : url('/mail', ['f' => $folder, 'p' => post('p'), 'q' => post('q')]);
    if (!$uids) { flash('warn', 'هیچ نامه‌ای انتخاب نشده است.'); redirect($back); }
    $im->select($folder);
    $n = fa_num(count($uids));
    switch ($act) {
        case 'read': $im->store($uids, '+', ['\\Seen']); break;
        case 'unread': $im->store($uids, '-', ['\\Seen']); break;
        case 'flag': $im->store($uids, '+', ['\\Flagged']); break;
        case 'unflag': $im->store($uids, '-', ['\\Flagged']); break;
        case 'delete':
            if ($folder === 'Trash') { $im->expungeUids($uids); flash('ok', "$n نامه برای همیشه پاک شد."); }
            else { $im->move($uids, 'Trash'); flash('ok', "$n نامه به سطل زباله رفت."); }
            break;
        case 'spam': $im->store($uids, '+', ['$Junk']); $im->move($uids, 'Junk'); flash('ok', "$n نامه به هرزنامه منتقل شد."); break;
        case 'notspam': $im->store($uids, '-', ['$Junk']); $im->move($uids, 'INBOX'); flash('ok', "$n نامه به صندوق ورودی برگشت."); break;
        case 'move':
            $to = post('to');
            $names = array_column($im->folders(), 'name');
            if (!in_array($to, $names, true) || $to === $folder) { flash('error', 'پوشه‌ی مقصد را انتخاب کنید.'); break; }
            $im->move($uids, $to); flash('ok', "$n نامه به «" . folder_label($to) . '» منتقل شد.');
            break;
        default: flash('error', 'کار نامعتبر.');
    }
    redirect($back);
}

function mail_empty(): void {
    if (!is_post()) redirect('/mail');
    $f = post('f');
    if (!in_array($f, ['Trash', 'Junk'], true)) forbidden();
    imap()->emptyFolder($f);
    flash('ok', '«' . folder_label($f) . '» خالی شد.');
    redirect(url('/mail', ['f' => $f]));
}

// ---------------- compose ----------------
function quote_text(string $t): string {
    return implode("\n", array_map(fn($l) => '> ' . $l, explode("\n", str_replace("\r\n", "\n", trim($t)))));
}
function subject_prefix(string $s, string $p): string { return preg_match('/^\s*' . preg_quote($p, '/') . ':/i', $s) ? $s : "$p: $s"; }

function mail_compose(): void {
    $s = require_mail();
    if (is_post()) { compose_submit(); return; }
    $im = imap();
    $mode = get('mode', 'new');
    $mb = q1('SELECT name, signature FROM mailboxes WHERE email=?', [$s['user']]) ?? ['name' => '', 'signature' => ''];
    $sig = trim((string)$mb['signature']) !== '' ? "\n\n-- \n" . trim((string)$mb['signature']) : '';
    $form = ['to' => get('to'), 'cc' => '', 'bcc' => '', 'subject' => '', 'body' => $sig, 'in_reply_to' => '', 'references' => '',
        'src_f' => '', 'src_uid' => '', 'draft_uid' => '', 'src_atts' => [], 'mode' => $mode, 'reply_f' => '', 'reply_uid' => ''];
    if (get('restore') === '1' && isset($_SESSION['compose_restore'])) {
        $form = array_merge($form, $_SESSION['compose_restore']); unset($_SESSION['compose_restore']);
        if ($form['src_f'] !== '' && (int)$form['src_uid'] > 0) {
            try { $form['src_atts'] = load_message($im, $form['src_f'], (int)$form['src_uid'])['bodies']['attachments']; } catch (Throwable) { $form['src_atts'] = []; }
        }
        $mode = 'restore';
    }
    if (in_array($mode, ['reply', 'replyall', 'forward', 'draft'], true)) {
        $f = cur_folder(); $uid = (int)get('uid');
        $msg = load_message($im, $f, $uid);
        $h = $msg['h'];
        $subject = Mime::decodeHeader(Mime::headerValue($h, 'subject'));
        $from = Mime::addressList(Mime::headerValue($h, 'from'));
        $replyTo = Mime::addressList(Mime::headerValue($h, 'reply-to')) ?: $from;
        $text = $msg['bodies']['text'] ?? Mime::htmlToText((string)($msg['bodies']['html'] ?? ''));
        $msgid = trim(Mime::headerValue($h, 'message-id'));
        $refs = trim(Mime::headerValue($h, 'references') . ' ' . $msgid);
        $fmt = fn(array $l) => implode(', ', array_map(fn($a) => $a['name'] !== '' ? Mime::formatAddressPlain($a) : $a['email'], $l));
        $dateTxt = fa_date(strtotime(Mime::headerValue($h, 'date')) ?: $msg['date']);
        $who = Mime::addrText($from);
        if ($mode === 'reply' || $mode === 'replyall') {
            $form['to'] = $fmt($replyTo);
            if ($mode === 'replyall') {
                $me = strtolower($s['user']);
                $others = array_filter(array_merge(Mime::addressList(Mime::headerValue($h, 'to'))), fn($a) => strtolower($a['email']) !== $me
                    && !in_array(strtolower($a['email']), array_map(fn($x) => strtolower($x['email']), $replyTo), true));
                $cc = array_filter(Mime::addressList(Mime::headerValue($h, 'cc')), fn($a) => strtolower($a['email']) !== $me);
                if ($others) $form['to'] .= ', ' . $fmt(array_values($others));
                $form['cc'] = $fmt(array_values($cc));
            }
            $form['subject'] = subject_prefix($subject, 'Re');
            $form['body'] = $sig . "\n\n" . "در {$dateTxt}، {$who} نوشت:\n" . quote_text($text);
            $form['in_reply_to'] = $msgid; $form['references'] = $refs;
            $form['reply_f'] = $f; $form['reply_uid'] = $uid;
        } elseif ($mode === 'forward') {
            $form['subject'] = subject_prefix($subject, 'Fwd');
            $form['body'] = $sig . "\n\n---------- نامه‌ی بازارسال‌شده ----------\nاز: $who\nتاریخ: $dateTxt\nموضوع: $subject\nبه: "
                . Mime::addrText(Mime::addressList(Mime::headerValue($h, 'to'))) . "\n\n" . $text;
            $form['src_f'] = $f; $form['src_uid'] = $uid; $form['src_atts'] = $msg['bodies']['attachments'];
        } else { // draft
            $form['to'] = $fmt(Mime::addressList(Mime::headerValue($h, 'to')));
            $form['cc'] = $fmt(Mime::addressList(Mime::headerValue($h, 'cc')));
            $form['bcc'] = $fmt(Mime::addressList(Mime::headerValue($h, 'bcc')));
            $form['subject'] = $subject; $form['body'] = $text;
            $form['in_reply_to'] = trim(Mime::headerValue($h, 'in-reply-to')); $form['references'] = trim(Mime::headerValue($h, 'references'));
            $form['src_f'] = $f; $form['src_uid'] = $uid; $form['src_atts'] = $msg['bodies']['attachments'];
            if ($f === 'Drafts') $form['draft_uid'] = $uid;
        }
    }
    render('compose', ['form' => $form, 'folders' => $im->folders(), 'folder' => '', 'quota' => $im->quota(), 'maxMb' => (int)cfg('max_upload_mb', 25)]);
}

/** Parse a recipient field into RFC 5322 strings + bare addresses; returns null on invalid input */
function parse_rcpt(string $field, array &$bad): array {
    $list = Mime::addressList(str_replace(['؛', '،'], [',', ','], $field));
    $out = [];
    foreach ($list as $a) {
        $e = trim($a['email']);
        if (!valid_any_email($e)) { $bad[] = $e !== '' ? $e : $a['name']; continue; }
        $out[] = ['email' => $e, 'hdr' => Mime::formatAddress($e, $a['name'])];
    }
    return $out;
}

function compose_submit(): void {
    $s = require_mail();
    $im = imap();
    $action = post('action') === 'draft' ? 'draft' : 'send';
    $bad = [];
    $to = parse_rcpt(post('to'), $bad); $cc = parse_rcpt(post('cc'), $bad); $bcc = parse_rcpt(post('bcc'), $bad);
    $subject = mb_substr(str_replace(["\r", "\n"], ' ', post('subject')), 0, 500);
    $body = str_replace("\r\n", "\n", post_raw('body'));
    $maxBytes = (int)cfg('max_upload_mb', 25) * 1048576;
    $back = function (string $err) use ($action) {
        flash('error', $err);
        // keep what the user typed
        $_SESSION['compose_restore'] = ['to' => post('to'), 'cc' => post('cc'), 'bcc' => post('bcc'), 'subject' => post('subject'), 'body' => post_raw('body'),
            'in_reply_to' => post('in_reply_to'), 'references' => post('references'), 'src_f' => post('src_f'), 'src_uid' => post('src_uid'),
            'draft_uid' => post('draft_uid'), 'reply_f' => post('reply_f'), 'reply_uid' => post('reply_uid')];
        redirect('/compose?restore=1');
    };
    if ($action === 'send') {
        if ($bad) $back('این نشانی‌ها درست نیستند: ' . implode('، ', array_map('strval', $bad)));
        if (!$to && !$cc && !$bcc) $back('دست‌کم یک گیرنده وارد کنید.');
        if (count($to) + count($cc) + count($bcc) > (int)cfg('limits.max_recipients', 100)) $back('تعداد گیرنده‌ها زیاد است.');
    }
    // attachments: new uploads + kept parts of the source message (forward / draft)
    $atts = []; $total = 0;
    if (!empty($_FILES['files']['name']) && is_array($_FILES['files']['name'])) {
        $fi = new finfo(FILEINFO_MIME_TYPE);
        foreach ($_FILES['files']['name'] as $i => $name) {
            $err = $_FILES['files']['error'][$i];
            if ($err === UPLOAD_ERR_NO_FILE) continue;
            if ($err !== UPLOAD_ERR_OK) $back('بارگذاری پیوست انجام نشد (حجم زیاد؟).');
            $tmp = $_FILES['files']['tmp_name'][$i];
            if (!is_uploaded_file($tmp)) continue;
            $total += filesize($tmp);
            if ($total > $maxBytes) $back('حجم پیوست‌ها از ' . fa_num(cfg('max_upload_mb', 25)) . ' مگابایت بیشتر است.');
            $atts[] = ['name' => safe_filename((string)$name), 'type' => $fi->file($tmp) ?: 'application/octet-stream', 'data' => (string)file_get_contents($tmp)];
        }
    }
    $srcF = post('src_f'); $srcUid = (int)post('src_uid');
    $keep = $_POST['keep'] ?? [];
    if ($srcF !== '' && $srcUid > 0 && is_array($keep) && $keep) {
        $src = load_message($im, $srcF, $srcUid);
        foreach ($src['bodies']['attachments'] as $p) {
            if (!in_array($p['id'], $keep, true)) continue;
            $data = Mime::decodeBody($p); $total += strlen($data);
            if ($total > $maxBytes) $back('حجم پیوست‌ها زیاد است.');
            $atts[] = ['name' => safe_filename($p['name'], 'attachment'), 'type' => $p['type'], 'data' => $data];
        }
    }
    $mb = q1('SELECT name FROM mailboxes WHERE email=?', [$s['user']]);
    $irt = post('in_reply_to'); $refs = post('references');
    $clean = fn(string $v) => preg_match('/^[\x21-\x7e <>]*$/', $v) ? mb_substr($v, 0, 2000) : '';
    $built = Mime::build([
        'from_email' => $s['user'], 'from_name' => (string)($mb['name'] ?? ''),
        'to' => array_column($to, 'hdr'), 'cc' => array_column($cc, 'hdr'), 'bcc' => array_column($bcc, 'hdr'),
        'subject' => $subject, 'text' => $body, 'html' => Mime::textToHtml($body),
        'in_reply_to' => $clean($irt), 'references' => $clean($refs), 'attachments' => $atts,
    ]);
    $draftUid = (int)post('draft_uid');
    if ($action === 'draft') {
        $new = $im->append('Drafts', $built['store'], ['\\Draft', '\\Seen']);
        if ($draftUid > 0) { $im->select('Drafts'); $im->expungeUids([$draftUid]); }
        flash('ok', 'پیش‌نویس ذخیره شد.');
        redirect($new ? url('/compose', ['mode' => 'draft', 'f' => 'Drafts', 'uid' => $new]) : '/mail?f=Drafts');
    }
    $pw = unseal_mail_password();
    $rcpts = array_unique(array_merge(array_column($to, 'email'), array_column($cc, 'email'), array_column($bcc, 'email')));
    try {
        (new Smtp(cfg('smtp.host'), (int)cfg('smtp.port')))->send($s['user'], (string)$pw, $s['user'], $rcpts, $built['send']);
    } catch (SmtpError $e) {
        error_log('[onwebs-webmail] smtp: ' . $e->getMessage());
        $em = $e->getMessage();
        $msg = match (true) {
            str_contains($em, 'Mailbox is full') || str_contains($em, '5.2.2') => 'صندوق گیرنده پر است؛ نامه ارسال نشد.',
            str_contains($em, '5.3.4') || str_contains($em, 'size') => 'حجم نامه بیش از حد مجاز است.',
            str_contains($em, 'User unknown') || str_contains($em, '5.1.1') => 'نشانی گیرنده در این سرور وجود ندارد.',
            str_contains($em, 'Sender address rejected') => 'اجازه‌ی ارسال با این نشانی را ندارید.',
            default => 'ارسال انجام نشد. دوباره امتحان کنید.',
        };
        $back($msg);
    }
    try { $im->append('Sent', $built['store'], ['\\Seen']); } catch (ImapError) { flash('warn', 'نامه ارسال شد ولی نسخه‌اش در «ارسال‌شده» ذخیره نشد (فضای صندوق پر است؟).'); }
    if ($draftUid > 0) { try { $im->select('Drafts'); $im->expungeUids([$draftUid]); } catch (ImapError) {} }
    if (post('reply_f') !== '' && (int)post('reply_uid') > 0) {
        try { $im->select(post('reply_f')); $im->store([(int)post('reply_uid')], '+', ['\\Answered']); } catch (ImapError) {}
    }
    flash('ok', 'نامه ارسال شد.');
    redirect('/mail');
}

// ---------------- folders ----------------
function mail_folders(): void {
    $im = imap();
    if (is_post()) {
        $op = post('op'); $name = trim(str_replace(['/', '\\', '*', '%', '.'], ' ', post('name')));
        $names = array_column($im->folders(), 'name');
        try {
            if ($op === 'create') {
                if ($name === '' || mb_strlen($name) > 60) flash('error', 'نام پوشه را درست وارد کنید.');
                elseif (in_array(Imap::utf7($name), $names, true)) flash('error', 'این پوشه وجود دارد.');
                else { $im->create($name); flash('ok', 'پوشه ساخته شد.'); }
            } elseif ($op === 'rename' || $op === 'delete') {
                $old = post('folder');
                if (!in_array($old, $names, true) || isset(SPECIAL[$old])) flash('error', 'این پوشه قابل تغییر نیست.');
                elseif ($op === 'delete') { $im->delete($old); flash('ok', 'پوشه حذف شد.'); }
                elseif ($name === '') flash('error', 'نام جدید را وارد کنید.');
                else { $im->rename($old, $name); flash('ok', 'نام پوشه عوض شد.'); }
            }
        } catch (ImapError) { flash('error', 'انجام نشد.'); }
        redirect('/folders');
    }
    render('folders', ['folders' => $im->folders(), 'folder' => '', 'quota' => $im->quota()]);
}

// ---------------- settings ----------------
function verify_mail_hash(string $pw, string $stored): bool {
    $h = preg_replace('/^\{[A-Z0-9-]+\}/', '', $stored);
    if ($h === '' || $h[0] !== '$') return false;
    $c = crypt($pw, $h);
    return is_string($c) && hash_equals($h, $c);
}

function jalali_to_gregorian(int $jy, int $jm, int $jd): array {
    $jy += 1595;
    $days = -355668 + (365 * $jy) + (intdiv($jy, 33) * 8) + intdiv((($jy % 33) + 3), 4) + $jd + (($jm < 7) ? ($jm - 1) * 31 : (($jm - 7) * 30) + 186);
    $gy = 400 * intdiv($days, 146097); $days %= 146097;
    if ($days > 36524) { $gy += 100 * intdiv(--$days, 36524); $days %= 36524; if ($days >= 365) $days++; }
    $gy += 4 * intdiv($days, 1461); $days %= 1461;
    if ($days > 365) { $gy += intdiv(($days - 1), 365); $days = ($days - 1) % 365; }
    $gd = $days + 1;
    $sal = [0, 31, (($gy % 4 === 0 && $gy % 100 !== 0) || ($gy % 400 === 0)) ? 29 : 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31];
    for ($gm = 0; $gm < 13 && $gd > $sal[$gm]; $gm++) $gd -= $sal[$gm];
    return [$gy, $gm, $gd];
}
/** "۱۴۰۵/۰۹/۲۰" → "2026-12-11"; '' → null; false on invalid */
function parse_jdate(string $s): string|null|false {
    $s = trim(strtr($s, ['۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9', '-' => '/']));
    if ($s === '') return null;
    if (!preg_match('#^(1[34]\d\d)/(\d{1,2})/(\d{1,2})$#', $s, $m)) return false;
    [$y, $mo, $d] = [(int)$m[1], (int)$m[2], (int)$m[3]];
    if ($mo < 1 || $mo > 12 || $d < 1 || $d > 31 || ($mo > 6 && $d > 30)) return false;
    [$gy, $gm, $gd] = jalali_to_gregorian($y, $mo, $d);
    return sprintf('%04d-%02d-%02d', $gy, $gm, $gd);
}
function jdate_input(?string $g): string {
    if (!$g) return '';
    [$y, $m, $d] = array_map('intval', explode('-', $g));
    [$jy, $jm, $jd] = gregorian_to_jalali($y, $m, $d);
    return fa_num(sprintf('%04d/%02d/%02d', $jy, $jm, $jd));
}

/** Shared by user settings and domain admin: validate + store vacation, then let the helper write the sieve script. */
function save_vacation(string $email, bool $on, string $subject, string $body, string $start, string $end): ?string {
    $st = parse_jdate($start); $en = parse_jdate($end);
    if ($st === false || $en === false) return 'تاریخ را به شکل ۱۴۰۵/۰۹/۲۰ وارد کنید.';
    return vacation_store($email, $on, $subject, $body, $st, $en);
}

function mail_settings(): void {
    $s = require_mail();
    $mb = q1('SELECT m.*, d.name AS domain FROM mailboxes m JOIN domains d ON d.id=m.domain_id WHERE m.email=?', [$s['user']]);
    if (!$mb) { logout_session('mail'); redirect('/login'); }
    if (is_post()) {
        $sec = post('section');
        if ($sec === 'profile') {
            $name = mb_substr(str_replace(["\r", "\n", '<', '>', '"'], '', post('name')), 0, 100);
            q('UPDATE mailboxes SET name=?, signature=? WHERE id=?', [$name, mb_substr(post_raw('signature'), 0, 2000), $mb['id']]);
            $_SESSION['mail']['name'] = $name;
            flash('ok', 'ذخیره شد.');
        } elseif ($sec === 'password') {
            $cur = post_raw('current'); $new = post_raw('new'); $new2 = post_raw('new2');
            if (login_blocked($s['user'], 'mail')) flash('error', 'تلاش‌های ناموفق زیاد بود؛ کمی بعد امتحان کنید.');
            elseif (!verify_mail_hash($cur, $mb['password'])) { record_login($s['user'], 'mail', false); flash('error', 'رمز فعلی درست نیست.'); }
            elseif ($new !== $new2) flash('error', 'تکرار رمز جدید یکسان نیست.');
            elseif ($p = password_problem($new, $s['user'])) flash('error', $p);
            else {
                q('UPDATE mailboxes SET password=?, password_changed_at=NOW() WHERE id=?', [mail_password_hash($new), $mb['id']]);
                mailctl('kick', $s['user']);
                $_SESSION['mail']['pw'] = seal_mail_password($new);
                audit('user.password', $s['user'], (int)$mb['domain_id']);
                flash('ok', 'رمز عوض شد. برنامه‌های ایمیل گوشی/کامپیوتر را هم با رمز جدید تنظیم کنید.');
            }
        } elseif ($sec === 'vacation') {
            $err = save_vacation($s['user'], post('active') === '1', post('subject'), post_raw('body'), post('start'), post('end'));
            if ($err) flash('error', $err); else { audit('user.vacation', $s['user'], (int)$mb['domain_id']); flash('ok', 'پاسخ خودکار ذخیره شد.'); }
        }
        redirect('/settings?tab=' . rawurlencode($sec));
    }
    $im = imap();
    render('settings', ['mb' => $mb, 'tab' => get('tab', 'profile'), 'folders' => $im->folders(), 'folder' => '', 'quota' => $im->quota()]);
}
