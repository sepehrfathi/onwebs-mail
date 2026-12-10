<?php
declare(strict_types=1);
require dirname(__DIR__) . '/src/lib.php';
require dirname(__DIR__) . '/src/Imap.php';
require dirname(__DIR__) . '/src/Mime.php';
require dirname(__DIR__) . '/src/Smtp.php';
require dirname(__DIR__) . '/src/Sanitizer.php';
require dirname(__DIR__) . '/src/MailApi.php';
require dirname(__DIR__) . '/src/mail.php';
require dirname(__DIR__) . '/src/admin.php';

date_default_timezone_set(cfg('timezone', 'Asia/Tehran'));
set_exception_handler(function (Throwable $e) {
    error_log('[onwebs-webmail] ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    if (!headers_sent()) http_response_code(500);
    render('error', ['title' => 'خطای سرور', 'msg' => 'مشکلی پیش آمد. چند لحظه بعد دوباره امتحان کنید.'], 'bare');
});

if (($_SERVER['HTTPS'] ?? '') !== 'on' && ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') !== 'https') {
    header('Location: https://' . ($_SERVER['HTTP_HOST'] ?? '') . ($_SERVER['REQUEST_URI'] ?? '/'), true, 301); exit;
}

$path = rtrim(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/', '/') ?: '/';
if ($path === '/theme.css') { theme_css(); exit; }

start_session();
if (is_post()) csrf_check();

match (true) {
    $path === '/' => redirect(isset($_SESSION['mail']) ? '/mail' : '/login'),
    $path === '/login' => mail_login(),
    $path === '/logout' => mail_logout(),
    $path === '/mail' => mail_list(),
    $path === '/mail/read' => mail_read(),
    $path === '/mail/frame' => mail_frame(),
    $path === '/mail/att' => mail_attachment(),
    $path === '/mail/source' => mail_source(),
    $path === '/mail/act' => mail_action(),
    $path === '/mail/empty' => mail_empty(),
    $path === '/compose' => mail_compose(),
    $path === '/folders' => mail_folders(),
    $path === '/settings' => mail_settings(),
    $path === '/admin' => admin_home(),
    $path === '/admin/login' => admin_login(),
    $path === '/admin/logout' => admin_logout(),
    $path === '/admin/domains' => admin_domains_post(),
    $path === '/admin/domain' => admin_domain_page(),
    $path === '/admin/mailbox' => admin_mailbox_page(),
    $path === '/admin/mailboxes' => admin_mailbox_create(),
    $path === '/admin/aliases' => admin_aliases_post(),
    $path === '/admin/admins' => admin_admins(),
    $path === '/admin/account' => admin_account(),
    $path === '/admin/log' => admin_log(),
    $path === '/admin/sso' => admin_sso(),
    default => not_found(),
};

function theme_css(): void {
    header('Content-Type: text/css; charset=utf-8');
    header('Cache-Control: public, max-age=3600');
    header('X-Content-Type-Options: nosniff');
    $c = fn(string $k, string $d) => preg_match('/^#[0-9a-fA-F]{3,8}$/', (string)cfg("brand.$k", $d)) ? cfg("brand.$k", $d) : $d;
    echo ":root{--brand:" . $c('color', '#10377A') . ";--brand-2:" . $c('color2', '#1d4ed8') . ";--brand-ink:" . $c('ink', '#0b1f45') . "}\n";
}
