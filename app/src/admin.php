<?php
/* Admin panel UI: super admin (all domains) + domain admin (one domain only).
 * All state changes go through MailApi (src/MailApi.php); this file only maps forms <-> service calls. */
declare(strict_types=1);

function admin_hash(string $pw): string { return password_hash($pw, defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT); }

/** Current admin, re-read from DB on every request (disable/role change takes effect immediately). */
function require_admin(): array {
    if (!isset($_SESSION['admin'])) {
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') $_SESSION['after_admin_login'] = $_SERVER['REQUEST_URI'] ?? '/admin';
        redirect('/admin/login');
    }
    $a = q1('SELECT a.id, a.username, a.role, a.domain_id, a.name, a.active, d.name AS domain, d.active AS domain_active
             FROM admins a LEFT JOIN domains d ON d.id=a.domain_id WHERE a.id=?', [$_SESSION['admin']['id']]);
    if (!$a || !$a['active'] || ($a['role'] === 'domain' && !$a['domain_id'])) { logout_session('admin'); flash('warn', 'حساب مدیریت در دسترس نیست.'); redirect('/admin/login'); }
    $_SESSION['admin']['role'] = $a['role'];
    $_SESSION['admin']['username'] = $a['username'];
    return $a;
}
function require_super(): array { $a = require_admin(); if ($a['role'] !== 'super') forbidden(); return $a; }
function is_super(array $a): bool { return $a['role'] === 'super'; }

/** Service bound to the logged-in admin's scope. */
function api_for(array $a): MailApi {
    return new MailApi(new Actor($a['role'], $a['role'] === 'domain' ? [(int)$a['domain_id']] : [], $a['username'], (int)$a['id']));
}
/** Run a service call; on ApiError flash it and go back. 403/404 render the error page. */
function svc(callable $fn, string $back): mixed {
    try { return $fn(); }
    catch (ApiError $e) {
        if ($e->http === 403) forbidden();
        if ($e->http === 404) not_found();
        flash('error', $e->getMessage()); redirect($back);
    }
}
function admin_domain(array $a, int $id): array { return svc(fn() => api_for($a)->domain($id), '/admin'); }
function admin_mailbox(array $a, int $id): array { return svc(fn() => api_for($a)->mailbox($id), '/admin'); }

// ---------------- auth ----------------
function admin_login(): void {
    if (isset($_SESSION['admin'])) redirect('/admin');
    if (is_post()) {
        $u = strtolower(post('username')); $pw = post_raw('password');
        if (login_blocked($u, 'admin')) { auth_log('blocked', $u, 'admin'); flash('error', 'تلاش‌های ناموفق زیاد بود. ۱۵ دقیقه‌ی دیگر دوباره امتحان کنید.'); redirect('/admin/login'); }
        $a = $u !== '' ? q1('SELECT * FROM admins WHERE username=?', [$u]) : null;
        $ok = $a && $a['active'] && password_verify($pw, $a['password_hash']);
        if (!$a) admin_hash($pw); // same cost as a real verify: do not reveal which usernames exist
        if ($ok && $a['role'] === 'domain' && !qv('SELECT active FROM domains WHERE id=?', [$a['domain_id']])) $ok = false;
        record_login($u, 'admin', (bool)$ok);
        if ($ok) {
            if (password_needs_rehash($a['password_hash'], defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT)) q('UPDATE admins SET password_hash=? WHERE id=?', [admin_hash($pw), $a['id']]);
            login_session('admin', ['id' => (int)$a['id'], 'username' => $a['username'], 'role' => $a['role']]);
            q('UPDATE admins SET last_login_at=NOW() WHERE id=?', [$a['id']]);
            audit('admin.login', $a['username'], $a['domain_id'] ? (int)$a['domain_id'] : null);
            $to = $_SESSION['after_admin_login'] ?? '/admin'; unset($_SESSION['after_admin_login']);
            redirect(str_starts_with($to, '/admin') ? $to : '/admin');
        }
        usleep(random_int(200000, 500000));
        flash('error', 'نام کاربری یا رمز درست نیست.');
        redirect('/admin/login');
    }
    render('admin_login', [], 'bare');
}
/** One-time login link issued by the hosting panel through the API (POST /api/v1/sso). */
function admin_sso(): void {
    $t = get('t');
    usleep(random_int(50000, 150000));
    $row = preg_match('/^[A-Za-z0-9_-]{40,64}$/', $t) ? q1('SELECT * FROM sso_tickets WHERE token_hash=?', [hash('sha256', $t)]) : null;
    $ok = $row && $row['used_at'] === null && strtotime((string)$row['expires_at']) >= time()
        && q('UPDATE sso_tickets SET used_at=NOW() WHERE id=? AND used_at IS NULL', [$row['id']])->rowCount() === 1;
    $a = $ok ? q1("SELECT a.* FROM admins a JOIN domains d ON d.id=a.domain_id WHERE a.id=? AND a.active=1 AND a.role='domain' AND d.active=1", [$row['admin_id']]) : null;
    if (!$a) { auth_log('failure', 'sso', 'admin'); flash('error', 'لینک ورود نامعتبر است یا منقضی شده. از پنل هاست دوباره وارد شوید.'); redirect('/admin/login'); }
    if (isset($_SESSION['admin'])) logout_session('admin');
    login_session('admin', ['id' => (int)$a['id'], 'username' => $a['username'], 'role' => $a['role']]);
    q('UPDATE admins SET last_login_at=NOW() WHERE id=?', [$a['id']]);
    audit('admin.sso_login', $a['username'] . ' via ' . $row['created_by'], (int)$a['domain_id']);
    redirect('/admin');
}
function admin_logout(): void {
    if (!is_post()) redirect('/admin');
    logout_session('admin'); flash('ok', 'از پنل مدیریت خارج شدید.'); redirect('/admin/login');
}

// ---------------- dashboard / domains ----------------
function admin_home(): void {
    $a = require_admin();
    if (!is_super($a)) redirect('/admin/domain?id=' . (int)$a['domain_id']);
    $domains = api_for($a)->listDomains();
    $totals = q1('SELECT (SELECT COUNT(*) FROM mailboxes) mb, (SELECT COUNT(*) FROM aliases) al, (SELECT COALESCE(SUM(bytes),0) FROM quota_usage) used')
        ?? ['mb' => 0, 'al' => 0, 'used' => 0];
    render('admin_home', ['a' => $a, 'domains' => $domains, 'totals' => $totals, 'nav' => 'domains'], 'admin');
}

function read_limits(): array {
    $num = fn(string $k) => max(0, (int)fa_digits_to_en(post($k, '0')));
    $gb = fn(string $k) => (int)round(max(0, (float)fa_digits_to_en(post($k, '0'))) * 1024);
    return ['max_mailboxes' => $num('max_mailboxes'), 'max_aliases' => $num('max_aliases'), 'max_quota_mb' => $gb('max_quota_gb'),
        'default_quota_mb' => $num('default_quota_mb'), 'note' => mb_substr(post('note'), 0, 250)];
}
function fa_digits_to_en(string $s): string { return strtr($s, ['۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9', '٫' => '.', '/' => '.']); }

function admin_domains_post(): void {
    $a = require_super();
    if (!is_post()) redirect('/admin');
    $r = svc(fn() => api_for($a)->createDomain(post('name'), read_limits()), '/admin');
    flash($r['dkim_ok'] ? 'ok' : 'warn', $r['dkim_ok']
        ? "دامنه‌ی {$r['name']} اضافه شد. رکوردهای DNS را از زبانه‌ی «DNS» بردارید."
        : "دامنه اضافه شد ولی ساخت کلید DKIM انجام نشد؛ از زبانه‌ی DNS دوباره امتحان کنید.");
    redirect("/admin/domain?id={$r['id']}&tab=dns");
}

function admin_domain_page(): void {
    $a = require_admin();
    $api = api_for($a);
    $id = (int)(is_post() ? post('id') : get('id'));
    $d = admin_domain($a, $id);
    if (is_post()) {
        $op = post('op');
        if ($op === 'update') {
            svc(fn() => $api->updateDomain($id, read_limits() + ['active' => post('active') === '1']), "/admin/domain?id=$id&tab=settings");
            flash('ok', 'تنظیمات دامنه ذخیره شد.');
            redirect("/admin/domain?id=$id&tab=settings");
        }
        if ($op === 'delete') {
            svc(fn() => $api->deleteDomain($id, post('confirm')), "/admin/domain?id=$id&tab=settings");
            flash('ok', "دامنه‌ی {$d['name']} حذف شد. نامه‌ها تا ۳۰ روز روی سرور نگه داشته می‌شوند.");
            redirect('/admin');
        }
        if ($op === 'dkim') {
            $ok = svc(fn() => $api->regenerateDkim($id), "/admin/domain?id=$id&tab=dns");
            flash($ok ? 'ok' : 'error', $ok ? 'کلید DKIM آماده است.' : 'انجام نشد.');
            redirect("/admin/domain?id=$id&tab=dns");
        }
        if ($op === 'usage') {
            $api->refreshUsage($id);
            flash('ok', 'حجم مصرفی به‌روز شد.');
            redirect("/admin/domain?id=$id");
        }
        forbidden();
    }
    $tab = get('tab', 'mailboxes');
    $allowedTabs = is_super($a) ? ['mailboxes', 'aliases', 'dns', 'admins', 'settings', 'log'] : ['mailboxes', 'aliases', 'dns', 'log'];
    if (!in_array($tab, $allowedTabs, true)) $tab = 'mailboxes';
    $vars = ['a' => $a, 'd' => $d, 'tab' => $tab, 'st' => $api->stats($id), 'nav' => is_super($a) ? 'domains' : 'domain'];
    if ($tab === 'mailboxes') $vars['boxes'] = $api->listMailboxes($id);
    if ($tab === 'aliases') {
        $vars['aliases'] = $api->listAliases($id);
        $vars['boxEmails'] = array_column($api->listMailboxes($id), 'email');
    }
    if ($tab === 'dns') $vars['records'] = array_map(fn($r) => [$r['type'], $r['host'], $r['value'], $r['note']], $api->dnsRecords($id));
    if ($tab === 'admins') $vars['admins'] = $api->listAdmins($id);
    if ($tab === 'log') $vars['log'] = $api->log($id);
    render('admin_domain', $vars, 'admin');
}

// ---------------- mailboxes ----------------
function admin_mailbox_create(): void {
    $a = require_admin();
    if (!is_post()) redirect('/admin');
    $d = admin_domain($a, (int)post('domain_id'));
    $back = "/admin/domain?id={$d['id']}";
    $quota = post('quota_mb') === '' ? null : max(0, (int)fa_digits_to_en(post('quota_mb')));
    $r = svc(fn() => api_for($a)->createMailbox((int)$d['id'], post('local'), post('name'), $quota, post_raw('password')), $back);
    $_SESSION['show_secret'] = ['email' => $r['email'], 'password' => $r['password']];
    flash('ok', "صندوق {$r['email']} ساخته شد.");
    redirect($back);
}

function admin_mailbox_page(): void {
    $a = require_admin();
    $api = api_for($a);
    $mid = (int)(is_post() ? post('id') : get('id'));
    $m = admin_mailbox($a, $mid);
    $d = admin_domain($a, (int)$m['domain_id']);
    $self = "/admin/mailbox?id=$mid";
    if (is_post()) {
        $op = post('op');
        if ($op === 'update') {
            svc(fn() => $api->updateMailbox($mid, ['name' => post('name'), 'quota_mb' => max(0, (int)fa_digits_to_en(post('quota_mb', '0'))), 'active' => post('active') === '1']), $self);
            flash('ok', 'ذخیره شد.');
        } elseif ($op === 'password') {
            $pw = svc(fn() => $api->setMailboxPassword($mid, post_raw('password')), $self);
            $_SESSION['show_secret'] = ['email' => $m['email'], 'password' => $pw];
            flash('ok', 'رمز صندوق عوض شد.');
        } elseif ($op === 'vacation') {
            $st = parse_jdate(post('start')); $en = parse_jdate(post('end'));
            if ($st === false || $en === false) { flash('error', 'تاریخ را به شکل ۱۴۰۵/۰۹/۲۰ وارد کنید.'); redirect($self); }
            svc(fn() => $api->setVacation($mid, post('active') === '1', post('subject'), post_raw('body'), $st, $en), $self);
            flash('ok', 'پاسخ خودکار ذخیره شد.');
        } elseif ($op === 'forward') {
            $dest = svc(fn() => MailApi::cleanDestinations(post('dest')), $self);
            svc(fn() => $api->setForward($mid, $dest, post('keep') === '1'), $self);
            flash('ok', $dest ? 'فوروارد ذخیره شد.' : 'فوروارد خاموش شد.');
        } elseif ($op === 'delete') {
            svc(fn() => $api->deleteMailbox($mid, post('confirm')), $self);
            flash('ok', "صندوق {$m['email']} حذف شد. نامه‌هایش تا ۳۰ روز روی سرور نگه داشته می‌شود.");
            redirect('/admin/domain?id=' . $d['id']);
        }
        redirect($self);
    }
    $fw = q1('SELECT * FROM aliases WHERE source=?', [$m['email']]);
    $used = (int)qv('SELECT bytes FROM quota_usage WHERE username=?', [$m['email']]);
    render('admin_mailbox', ['a' => $a, 'd' => $d, 'm' => $m, 'fw' => $fw, 'used' => $used, 'nav' => is_super($a) ? 'domains' : 'domain'], 'admin');
}

// ---------------- aliases / forwarders ----------------
function admin_aliases_post(): void {
    $a = require_admin();
    $api = api_for($a);
    if (!is_post()) redirect('/admin');
    $op = post('op');
    if ($op === 'create') {
        $d = admin_domain($a, (int)post('domain_id'));
        $back = "/admin/domain?id={$d['id']}&tab=aliases";
        $src = svc(fn() => $api->createAlias((int)$d['id'], post('local'), post('dest')), $back);
        flash('ok', "نشانی $src ساخته شد.");
        redirect($back);
    }
    $al = svc(fn() => $api->alias((int)post('id')), '/admin');
    $back = "/admin/domain?id={$al['domain_id']}&tab=aliases";
    if ($op === 'update') { svc(fn() => $api->updateAlias((int)$al['id'], post('dest'), post('active') === '1'), $back); flash('ok', 'ذخیره شد.'); }
    elseif ($op === 'delete') { svc(fn() => $api->deleteAlias((int)$al['id']), $back); flash('ok', 'حذف شد.'); }
    redirect($back);
}

// ---------------- admins (super only) ----------------
function admin_admins(): void {
    $a = require_super();
    $api = api_for($a);
    if (is_post()) {
        $op = post('op');
        $back = post('back') !== '' && str_starts_with(post('back'), '/admin') ? post('back') : '/admin/admins';
        if ($op === 'create') {
            $u = strtolower(post('username'));
            $pw = svc(fn() => $api->createAdmin(post('role'), post('role') === 'super' ? null : (int)post('domain_id'), $u, post('name'), post_raw('password')), $back);
            $_SESSION['show_secret'] = ['email' => $u, 'password' => $pw, 'admin' => true];
            flash('ok', "مدیر $u ساخته شد.");
            redirect($back);
        }
        $t = svc(fn() => $api->admin((int)post('id')), $back);
        if ($op === 'password') {
            $pw = svc(fn() => $api->resetAdminPassword((int)$t['id']), $back);
            $_SESSION['show_secret'] = ['email' => $t['username'], 'password' => $pw, 'admin' => true];
            flash('ok', 'رمز جدید ساخته شد.');
        } elseif ($op === 'toggle') { svc(fn() => $api->setAdminActive((int)$t['id']), $back); flash('ok', 'وضعیت عوض شد.'); }
        elseif ($op === 'delete') { svc(fn() => $api->deleteAdmin((int)$t['id']), $back); flash('ok', 'حذف شد.'); }
        redirect($back);
    }
    $admins = $api->listAdmins();
    $domains = q('SELECT id, name FROM domains ORDER BY name')->fetchAll();
    render('admin_admins', ['a' => $a, 'admins' => $admins, 'domains' => $domains, 'nav' => 'admins'], 'admin');
}

function admin_account(): void {
    $a = require_admin();
    if (is_post()) {
        $row = q1('SELECT * FROM admins WHERE id=?', [$a['id']]);
        $cur = post_raw('current'); $new = post_raw('new');
        if (login_blocked($a['username'], 'admin')) flash('error', 'تلاش‌های ناموفق زیاد بود؛ کمی بعد امتحان کنید.');
        elseif (!password_verify($cur, $row['password_hash'])) { record_login($a['username'], 'admin', false); flash('error', 'رمز فعلی درست نیست.'); }
        elseif ($new !== post_raw('new2')) flash('error', 'تکرار رمز جدید یکسان نیست.');
        elseif ($p = password_problem($new, $a['username'])) flash('error', $p);
        else {
            q('UPDATE admins SET password_hash=?, name=? WHERE id=?', [admin_hash($new), mb_substr(post('name'), 0, 100), $a['id']]);
            audit('admin.own_password', $a['username'], $a['domain_id'] ? (int)$a['domain_id'] : null);
            session_regenerate_id(true);
            flash('ok', 'رمز پنل عوض شد.');
        }
        redirect('/admin/account');
    }
    render('admin_account', ['a' => $a, 'nav' => 'account'], 'admin');
}

function admin_log(): void {
    $a = require_super();
    $log = api_for($a)->log(null, 300);
    render('admin_log', ['a' => $a, 'log' => $log, 'nav' => 'log'], 'admin');
}
