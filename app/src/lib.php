<?php
/*
 * OnWebs Mail — core helpers (config, DB, session, CSRF, rate limits, rendering)
 * Product of ویرا وب آریا (OnWebs). Brand/limits come from config/config.php only.
 */
declare(strict_types=1);

const APP_VERSION = '1.0.0';
define('APP_ROOT', dirname(__DIR__));

function cfg(string $key, mixed $default = null): mixed {
    static $c = null;
    if ($c === null) $c = require APP_ROOT . '/config/config.php';
    $v = $c;
    foreach (explode('.', $key) as $k) {
        if (!is_array($v) || !array_key_exists($k, $v)) return $default;
        $v = $v[$k];
    }
    return $v;
}
function brand(string $k): string { return (string)cfg("brand.$k", ''); }

// ---------------- database ----------------
function db(): PDO {
    static $pdo = null;
    if ($pdo) return $pdo;
    $pdo = new PDO('mysql:host=' . cfg('db.host') . ';dbname=' . cfg('db.name') . ';charset=utf8mb4', cfg('db.user'), cfg('db.pass'), [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    return $pdo;
}
function q(string $sql, array $p = []): PDOStatement { $st = db()->prepare($sql); $st->execute($p); return $st; }
function q1(string $sql, array $p = []): ?array { $r = q($sql, $p)->fetch(); return $r ?: null; }
function qv(string $sql, array $p = []): mixed { $r = q($sql, $p)->fetchColumn(); return $r === false ? null : $r; }

// ---------------- request / response ----------------
function client_ip(): string { return (string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'); }
function is_post(): bool { return ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST'; }
function post(string $k, string $d = ''): string { $v = $_POST[$k] ?? $d; return is_string($v) ? trim($v) : $d; }
function get(string $k, string $d = ''): string { $v = $_GET[$k] ?? $d; return is_string($v) ? trim($v) : $d; }
function post_raw(string $k): string { $v = $_POST[$k] ?? ''; return is_string($v) ? $v : ''; }
function h(?string $s): string { return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function url(string $path, array $params = []): string {
    $params = array_filter($params, fn($v) => $v !== null && $v !== '');
    return $path . ($params ? '?' . http_build_query($params) : '');
}
function redirect(string $to): never { header('Location: ' . $to, true, 303); exit; }
function not_found(): never { http_response_code(404); render('error', ['title' => 'پیدا نشد', 'msg' => 'صفحه‌ای که دنبالش بودید وجود ندارد.'], 'bare'); exit; }
function forbidden(): never { http_response_code(403); render('error', ['title' => 'دسترسی ندارید', 'msg' => 'اجازه‌ی این کار را ندارید.'], 'bare'); exit; }

function security_headers(): void {
    header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; font-src 'self'; frame-src 'self'; frame-ancestors 'none'; form-action 'self'; base-uri 'none'; object-src 'none'");
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: no-referrer');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=(), interest-cohort=()');
    header('Cross-Origin-Opener-Policy: same-origin');
    header('Cache-Control: no-store, private');
}

// ---------------- session ----------------
function start_session(): void {
    $dir = cfg('data_dir') . '/sessions';
    session_save_path($dir);
    session_name('OWMAIL');
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.gc_maxlifetime', (string)cfg('session_max', 43200));
    ini_set('session.sid_length', '48');
    ini_set('session.sid_bits_per_character', '6');
    session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => true, 'httponly' => true, 'samesite' => 'Strict']);
    session_start();
    $now = time();
    $idle = (int)cfg('session_idle', 1800);
    foreach (['mail', 'admin'] as $area) {
        if (!isset($_SESSION[$area])) continue;
        $s = $_SESSION[$area];
        if ($now - ($s['seen'] ?? 0) > $idle || $now - ($s['since'] ?? 0) > (int)cfg('session_max', 43200)
            || ($s['ua'] ?? '') !== substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 200)) {
            unset($_SESSION[$area]);
            $_SESSION['flash'][] = ['warn', 'نشست شما به پایان رسید؛ دوباره وارد شوید.'];
        } else {
            $_SESSION[$area]['seen'] = $now;
        }
    }
}
function login_session(string $area, array $data): void {
    session_regenerate_id(true);
    $_SESSION[$area] = $data + ['since' => time(), 'seen' => time(), 'ua' => substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 200)];
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}
function logout_session(string $area): void {
    unset($_SESSION[$area]);
    if ($area === 'mail') setcookie('OWKEY', '', ['expires' => 1, 'path' => '/', 'secure' => true, 'httponly' => true, 'samesite' => 'Strict']);
    session_regenerate_id(true);
}

// IMAP password: ciphertext in the server-side session, key only in the browser cookie.
function seal_mail_password(string $pw): string {
    $key = random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
    $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    setcookie('OWKEY', sodium_bin2base64($key, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING),
        ['expires' => 0, 'path' => '/', 'secure' => true, 'httponly' => true, 'samesite' => 'Strict']);
    $_COOKIE['OWKEY'] = sodium_bin2base64($key, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
    return base64_encode($nonce . sodium_crypto_secretbox($pw, $nonce, $key));
}
function unseal_mail_password(): ?string {
    $blob = $_SESSION['mail']['pw'] ?? null; $k = $_COOKIE['OWKEY'] ?? '';
    if (!$blob || !is_string($k) || $k === '') return null;
    try { $key = sodium_base642bin($k, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING); } catch (Throwable) { return null; }
    if (strlen($key) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) return null;
    $raw = base64_decode($blob, true);
    if ($raw === false || strlen($raw) < SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) return null;
    $pw = sodium_crypto_secretbox_open(substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $key);
    return $pw === false ? null : $pw;
}

// ---------------- CSRF ----------------
function csrf_token(): string {
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
    return $_SESSION['csrf'];
}
function csrf_field(): string { return '<input type="hidden" name="_csrf" value="' . h(csrf_token()) . '">'; }
function csrf_check(): void {
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    $host = $_SERVER['HTTP_HOST'] ?? '';
    if ($origin !== '' && $origin !== 'null' && parse_url($origin, PHP_URL_HOST) !== parse_url('https://' . $host, PHP_URL_HOST)) {
        http_response_code(400); exit('bad origin');
    }
    $t = $_POST['_csrf'] ?? '';
    if (!is_string($t) || empty($_SESSION['csrf']) || !hash_equals($_SESSION['csrf'], $t)) {
        http_response_code(400);
        render('error', ['title' => 'درخواست نامعتبر', 'msg' => 'فرم منقضی شده است. صفحه را دوباره باز کنید و دوباره امتحان کنید.'], 'bare');
        exit;
    }
}

// ---------------- flash ----------------
function flash(string $type, string $msg): void { $_SESSION['flash'][] = [$type, $msg]; }
function take_flashes(): array { $f = $_SESSION['flash'] ?? []; unset($_SESSION['flash']); return $f; }

// ---------------- rendering ----------------
function render(string $view, array $vars = [], string $layout = 'mail'): void {
    security_headers();
    header('Content-Type: text/html; charset=utf-8');
    extract($vars, EXTR_SKIP);
    ob_start();
    require APP_ROOT . "/views/$view.php";
    $content = ob_get_clean();
    require APP_ROOT . "/views/layout_$layout.php";
}
function asset(string $p): string {
    $f = APP_ROOT . '/public/assets/' . $p;
    return '/assets/' . $p . (is_file($f) ? '?v=' . substr(md5((string)filemtime($f)), 0, 8) : '');
}
function icon(string $name): string {
    return '<svg class="ic" aria-hidden="true"><use href="' . asset('icons.svg') . '#' . h($name) . '"></use></svg>';
}

// ---------------- formatting ----------------
function fa_num(string|int|float $s): string { return strtr((string)$s, ['0' => '۰', '1' => '۱', '2' => '۲', '3' => '۳', '4' => '۴', '5' => '۵', '6' => '۶', '7' => '۷', '8' => '۸', '9' => '۹']); }
function fa_size(int|float $bytes): string {
    if ($bytes < 1024) return fa_num((int)$bytes) . ' بایت';
    if ($bytes < 1048576) return fa_num(round($bytes / 1024)) . ' کیلوبایت';
    if ($bytes < 1073741824) return fa_num(round($bytes / 1048576, 1)) . ' مگابایت';
    return fa_num(round($bytes / 1073741824, 2)) . ' گیگابایت';
}
function fa_mb(int $mb): string { return $mb <= 0 ? 'نامحدود' : ($mb >= 1024 && $mb % 1024 === 0 ? fa_num($mb / 1024) . ' گیگابایت' : fa_num($mb) . ' مگابایت'); }
function gregorian_to_jalali(int $gy, int $gm, int $gd): array {
    $g_d_m = [0, 31, 59, 90, 120, 151, 181, 212, 243, 273, 304, 334];
    $gy2 = ($gm > 2) ? ($gy + 1) : $gy;
    $days = 355666 + (365 * $gy) + intdiv($gy2 + 3, 4) - intdiv($gy2 + 99, 100) + intdiv($gy2 + 399, 400) + $gd + $g_d_m[$gm - 1];
    $jy = -1595 + (33 * intdiv($days, 12053));
    $days %= 12053;
    $jy += 4 * intdiv($days, 1461);
    $days %= 1461;
    if ($days > 365) { $jy += intdiv($days - 1, 365); $days = ($days - 1) % 365; }
    if ($days < 186) { $jm = 1 + intdiv($days, 31); $jd = 1 + ($days % 31); }
    else { $jm = 7 + intdiv($days - 186, 30); $jd = 1 + (($days - 186) % 30); }
    return [$jy, $jm, $jd];
}
const FA_MONTHS = ['', 'فروردین', 'اردیبهشت', 'خرداد', 'تیر', 'مرداد', 'شهریور', 'مهر', 'آبان', 'آذر', 'دی', 'بهمن', 'اسفند'];
function fa_date(int|string|null $ts, bool $short = false): string {
    if ($ts === null || $ts === '' || $ts === 0) return '';
    if (!is_int($ts)) { $ts = strtotime((string)$ts); if (!$ts) return ''; }
    $tz = new DateTimeZone(cfg('timezone', 'Asia/Tehran'));
    $d = (new DateTimeImmutable('@' . $ts))->setTimezone($tz);
    [$jy, $jm, $jd] = gregorian_to_jalali((int)$d->format('Y'), (int)$d->format('n'), (int)$d->format('j'));
    $time = fa_num($d->format('H:i'));
    if ($short) {
        $now = new DateTimeImmutable('now', $tz);
        if ($d->format('Y-m-d') === $now->format('Y-m-d')) return $time;
        [$ny] = gregorian_to_jalali((int)$now->format('Y'), (int)$now->format('n'), (int)$now->format('j'));
        return fa_num($jd) . ' ' . FA_MONTHS[$jm] . ($jy !== $ny ? ' ' . fa_num($jy) : '');
    }
    return fa_num($jd) . ' ' . FA_MONTHS[$jm] . ' ' . fa_num($jy) . '، ساعت ' . $time;
}

// ---------------- validation ----------------
function valid_domain(string $d): bool { return strlen($d) <= 253 && (bool)preg_match('/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)+$/', $d); }
function valid_local(string $l): bool { return (bool)preg_match('/^[a-z0-9][a-z0-9._+-]{0,63}$/', $l) && !str_contains($l, '..') && !str_ends_with($l, '.'); }
function valid_email(string $e): bool {
    $e = strtolower($e);
    if (!str_contains($e, '@')) return false;
    [$l, $d] = explode('@', $e, 2);
    return valid_local($l) && valid_domain($d);
}
function valid_any_email(string $e): bool { return (bool)filter_var($e, FILTER_VALIDATE_EMAIL) && strlen($e) <= 254; }
function password_problem(string $pw, string $user = ''): ?string {
    if (mb_strlen($pw) < 8) return 'رمز باید دست‌کم ۸ نویسه باشد.';
    if (mb_strlen($pw) > 128) return 'رمز خیلی بلند است.';
    if ($user !== '' && stripos($pw, explode('@', $user)[0]) !== false && strlen(explode('@', $user)[0]) >= 3) return 'رمز نباید شامل نام کاربری باشد.';
    if (preg_match('/^(.)\1+$/u', $pw) || in_array(strtolower($pw), ['12345678', '123456789', 'password', 'qwerty123', '11111111', 'password1', '1234567890'], true)) return 'این رمز خیلی ساده است.';
    $classes = (int)preg_match('/[a-z]/', $pw) + (int)preg_match('/[A-Z]/', $pw) + (int)preg_match('/[0-9]/', $pw) + (int)preg_match('/[^a-zA-Z0-9]/', $pw);
    if ($classes < 2) return 'رمز باید ترکیبی از حروف و عدد (یا نماد) باشد.';
    return null;
}
function gen_password(): string {
    $chars = 'abcdefghijkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    do {
        $p = '';
        for ($i = 0; $i < 14; $i++) $p .= $chars[random_int(0, strlen($chars) - 1)];
    } while (!preg_match('/[a-z]/', $p) || !preg_match('/[A-Z]/', $p) || !preg_match('/[0-9]/', $p));
    return substr($p, 0, 7) . '-' . substr($p, 7);
}
// Dovecot-compatible hash for mailbox passwords (scheme CRYPT / SHA512-CRYPT)
function mail_password_hash(string $pw): string {
    $salt = substr(strtr(base64_encode(random_bytes(12)), '+', '.'), 0, 16);
    return '{SHA512-CRYPT}' . crypt($pw, '$6$rounds=50000$' . $salt . '$');
}

// ---------------- audit / auth log / rate limit ----------------
function audit(string $action, string $target = '', ?int $domain_id = null): void {
    $actor = $_SESSION['admin']['username'] ?? ($_SESSION['mail']['user'] ?? '-');
    $role = $_SESSION['admin']['role'] ?? (isset($_SESSION['mail']) ? 'user' : '-');
    try { q('INSERT INTO audit_log(actor,role,domain_id,action,target,ip) VALUES(?,?,?,?,?,?)', [$actor, $role, $domain_id, $action, mb_substr($target, 0, 300), client_ip()]); } catch (Throwable) {}
}
function auth_log(string $result, string $user, string $kind): void {
    $user = preg_replace('/[^\x21-\x7e]/', '?', mb_substr($user, 0, 100));
    $line = sprintf("%s onwebs-webmail[%d]: auth %s kind=%s ip=%s user=%s\n", date('Y-m-d H:i:s'), getmypid(), $result, $kind, client_ip(), $user);
    @file_put_contents(cfg('auth_log'), $line, FILE_APPEND | LOCK_EX);
}
function login_blocked(string $user, string $kind): bool {
    $ipFails = (int)qv('SELECT COUNT(*) FROM login_attempts WHERE ip=? AND success=0 AND created_at > NOW() - INTERVAL 15 MINUTE', [client_ip()]);
    if ($ipFails >= (int)cfg('limits.ip_fails', 15)) return true;
    if ($user === '') return false;
    $uFails = (int)qv('SELECT COUNT(*) FROM login_attempts WHERE username=? AND kind=? AND success=0 AND created_at > NOW() - INTERVAL 15 MINUTE', [$user, $kind]);
    return $uFails >= (int)cfg('limits.user_fails', 6);
}
function record_login(string $user, string $kind, bool $ok): void {
    q('INSERT INTO login_attempts(ip,username,kind,success) VALUES(?,?,?,?)', [client_ip(), mb_substr($user, 0, 320), $kind, $ok ? 1 : 0]);
    if (random_int(1, 50) === 1) q('DELETE FROM login_attempts WHERE created_at < NOW() - INTERVAL 7 DAY');
    auth_log($ok ? 'success' : 'failure', $user, $kind);
}

// ---------------- root helper (unix socket, DB-state driven) ----------------
function mailctl(string $cmd, string $arg = ''): array {
    $s = @stream_socket_client('unix://' . cfg('mailctl_socket'), $en, $es, 5);
    if (!$s) return ['ok' => false, 'error' => 'helper unavailable'];
    stream_set_timeout($s, 120);
    fwrite($s, json_encode(['cmd' => $cmd, 'arg' => $arg]) . "\n");
    stream_socket_shutdown($s, STREAM_SHUT_WR);
    $r = stream_get_contents($s); fclose($s);
    $j = json_decode((string)$r, true);
    return is_array($j) ? $j : ['ok' => false, 'error' => 'bad helper reply'];
}
