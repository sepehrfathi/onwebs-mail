<?php
/*
 * OnWebs Mail internal JSON API (v1) — for the hosting panel and other trusted server-side callers.
 * Served ONLY on http://127.0.0.1:8787/api/v1/ (separate nginx server; not reachable from the internet).
 *
 * Auth:  Authorization: Bearer <token>          (token hashes in table api_tokens)
 * Scope: X-OnWebs-Scope: super                  (whole server; token must allow it)
 *        X-OnWebs-Scope: domain:a.com,b.com     (acts as domain admin of exactly these domains)
 * Audit: X-OnWebs-Actor: panel:client1          (optional label written to the audit log)
 * Body:  JSON. Reply: {"ok":true,...} | {"ok":false,"error":"code","message":"Persian text"}
 */
declare(strict_types=1);
require dirname(__DIR__) . '/src/lib.php';
require dirname(__DIR__) . '/src/MailApi.php';
require dirname(__DIR__) . '/src/admin.php';
date_default_timezone_set(cfg('timezone', 'Asia/Tehran'));

function out(int $http, array $body): never {
    http_response_code($http);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
function err(int $http, string $code, string $msg): never { out($http, ['ok' => false, 'error' => $code, 'message' => $msg]); }

set_exception_handler(function (Throwable $e) {
    if ($e instanceof ApiError) err($e->http, $e->codeName, $e->getMessage());
    error_log('[onwebs-mail-api] ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    err(500, 'server_error', 'خطای سرور.');
});

// ---------- authenticate ----------
$auth = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? '');
if (!preg_match('/^Bearer\s+([A-Za-z0-9_-]{32,128})$/', $auth, $mt)) err(401, 'unauthorized', 'توکن ارسال نشده است.');
$tok = q1('SELECT * FROM api_tokens WHERE token_hash=? AND active=1', [hash('sha256', $mt[1])]);
if (!$tok) { auth_log('failure', 'api-token', 'api'); err(401, 'unauthorized', 'توکن نامعتبر است.'); }
q('UPDATE api_tokens SET last_used_at=NOW() WHERE id=?', [$tok['id']]);

// ---------- scope (explicit, never implied) ----------
$scopeHdr = trim((string)($_SERVER['HTTP_X_ONWEBS_SCOPE'] ?? ''));
$label = preg_replace('/[^A-Za-z0-9._:@-]/', '', (string)($_SERVER['HTTP_X_ONWEBS_ACTOR'] ?? ''));
$name = 'api:' . $tok['name'] . ($label !== '' ? '/' . substr($label, 0, 60) : '');
$allowed = $tok['max_scope'] === 'super' ? null : array_filter(array_map('trim', explode(',', strtolower((string)$tok['domains']))));
if ($scopeHdr === 'super') {
    if ($allowed !== null) err(403, 'forbidden', 'این توکن اجازه‌ی دسترسی کامل ندارد.');
    $actor = new Actor('super', [], $name);
} elseif (preg_match('/^domain:(.+)$/i', $scopeHdr, $sm)) {
    $names = array_values(array_unique(array_filter(array_map(fn($x) => strtolower(trim($x)), explode(',', $sm[1])))));
    if (!$names || count($names) > 100) err(400, 'bad_scope', 'فهرست دامنه‌ها نامعتبر است.');
    if ($allowed !== null && array_diff($names, $allowed)) err(403, 'forbidden', 'این توکن به یکی از این دامنه‌ها دسترسی ندارد.');
    $ph = implode(',', array_fill(0, count($names), '?'));
    $ids = array_map('intval', q("SELECT id FROM domains WHERE name IN ($ph)", $names)->fetchAll(PDO::FETCH_COLUMN));
    $actor = new Actor('domain', $ids, $name);
} else err(400, 'bad_scope', 'سرآیند X-OnWebs-Scope لازم است (super یا domain:example.com).');
$api = new MailApi($actor);

// ---------- request ----------
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$path = rtrim((string)parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH), '/');
if (!str_starts_with($path, '/api/v1')) err(404, 'not_found', 'مسیر پیدا نشد.');
$path = substr($path, 7) ?: '/';
$in = [];
if (in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
    $raw = file_get_contents('php://input', false, null, 0, 1048576) ?: '';
    if ($raw !== '') { $in = json_decode($raw, true); if (!is_array($in)) err(400, 'bad_json', 'بدنه‌ی درخواست JSON معتبر نیست.'); }
}
$s = fn(string $k, string $d = '') => is_string($in[$k] ?? null) ? $in[$k] : $d;
// accepted alternative field names (hosting panel): local_part, destinations, destination, source
$list = function (string ...$keys) use ($in): array|string {
    foreach ($keys as $k) if (isset($in[$k])) return is_array($in[$k]) ? $in[$k] : (is_string($in[$k]) ? $in[$k] : []);
    return [];
};
$localOf = function (string $d) use ($in, $s): string {
    $v = $s('local') !== '' ? $s('local') : ($s('local_part') !== '' ? $s('local_part') : $s('source'));
    $suffix = '@' . strtolower((string)$d);
    return str_ends_with(strtolower($v), $suffix) ? substr($v, 0, -strlen($suffix)) : $v;
};
$seg = '([^/]+)';
$routes = [
    ['GET', '/whoami', fn() => ['scope' => $actor->role, 'domains' => array_column($api->listDomains(), 'name'), 'actor' => $actor->name]],
    // domains
    ['GET', '/domains', fn() => ['domains' => $api->listDomainsPublic()]],
    ['POST', '/domains', fn() => $api->createDomain($s('name'), $in)],
    ['GET', "/domains/$seg", fn($d) => ['domain' => $api->domainPublic($d)]],
    ['PATCH', "/domains/$seg", fn($d) => [$api->updateDomain($d, $in), 'domain' => $api->domainPublic($d)]],
    ['DELETE', "/domains/$seg", fn($d) => ['deleted_mailboxes' => $api->deleteDomain($d, $s('confirm'))]],
    ['GET', "/domains/$seg/dns", fn($d) => ['records' => $api->dnsRecords($d)]],
    ['POST', "/domains/$seg/dkim", fn($d) => ['dkim_ok' => $api->regenerateDkim($d)]],
    ['POST', "/domains/$seg/usage", fn($d) => [$api->refreshUsage($d), 'domain' => $api->domainPublic($d)]],
    ['GET', "/domains/$seg/log", fn($d) => ['log' => array_map(fn($r) => array_intersect_key($r, array_flip(['created_at', 'actor', 'role', 'action', 'target', 'ip'])), $api->log((int)$api->domain($d)['id'], (int)($_GET['limit'] ?? 200)))]],
    // mailboxes
    ['GET', "/domains/$seg/mailboxes", fn($d) => ['mailboxes' => $api->listMailboxesPublic($d)]],
    ['POST', "/domains/$seg/mailboxes", fn($d) => $api->createMailbox($d, $localOf($d), $s('name'), isset($in['quota_mb']) ? max(0, (int)$in['quota_mb']) : null, $s('password'))],
    ['GET', "/mailboxes/$seg", fn($m) => ['mailbox' => $api->mailboxPublic($m)]],
    ['PATCH', "/mailboxes/$seg", fn($m) => [$api->updateMailbox($m, $in), 'mailbox' => $api->mailboxPublic($m)]],
    ['DELETE', "/mailboxes/$seg", fn($m) => [$api->deleteMailbox($m), 'deleted' => true]],
    ['POST', "/mailboxes/$seg/password", fn($m) => ['password' => $api->setMailboxPassword($m, $s('password'))]],
    ['PUT', "/mailboxes/$seg/forward", fn($m) => [$api->setForward($m, (array)$list('to', 'destinations', 'destination'), ($in['keep_copy'] ?? true) !== false), 'mailbox' => $api->mailboxPublic($m)]],
    ['PUT', "/mailboxes/$seg/vacation", fn($m) => [$api->setVacation($m, ($in['active'] ?? false) === true, $s('subject'), $s('body'), $s('start') ?: null, $s('end') ?: null), 'mailbox' => $api->mailboxPublic($m)]],
    // aliases
    ['GET', "/domains/$seg/aliases", fn($d) => ['aliases' => $api->listAliasesPublic($d)]],
    ['POST', "/domains/$seg/aliases", fn($d) => ['source' => $api->createAlias($d, $localOf($d), $list('to', 'destinations', 'destination'))]],
    ['PATCH', "/aliases/$seg", fn($a) => [$api->updateAlias($a, $list('to', 'destinations', 'destination'), ($in['active'] ?? true) !== false), 'updated' => true]],
    ['DELETE', "/aliases/$seg", fn($a) => [$api->deleteAlias($a), 'deleted' => true]],
    // mail-admin accounts
    ['GET', "/domains/$seg/admins", fn($d) => ['admins' => array_map(fn($r) => array_intersect_key($r, array_flip(['id', 'username', 'role', 'name', 'active', 'last_login_at', 'created_at'])), $api->listAdmins($d))]],
    ['POST', "/domains/$seg/admins", fn($d) => ['username' => strtolower(trim($s('username'))), 'password' => $api->createAdmin('domain', $d, $s('username'), $s('name'), $s('password'))]],
    ['POST', "/admins/$seg/password", fn($u) => ['password' => $api->resetAdminPassword($u)]],
    ['PATCH', "/admins/$seg", fn($u) => ['active' => $api->setAdminActive($u, ($in['active'] ?? true) !== false)]],
    ['DELETE', "/admins/$seg", fn($u) => [$api->deleteAdmin($u), 'deleted' => true]],
    ['POST', '/sso', fn() => $api->ssoTicket($s('username'))],
];
$methodSeen = false;
foreach ($routes as [$m, $pattern, $fn]) {
    if (!preg_match('#^' . $pattern . '$#', $path, $mm)) continue;
    $methodSeen = true;
    if ($m !== $method) continue;
    $args = array_map('rawurldecode', array_slice($mm, 1));
    $r = $fn(...$args);
    unset($r[0]); // discard void results of chained calls
    out($method === 'POST' && !str_ends_with($path, '/password') && $path !== '/sso' && !str_ends_with($path, '/usage') && !str_ends_with($path, '/dkim') ? 201 : 200, ['ok' => true] + $r);
}
err($methodSeen ? 405 : 404, $methodSeen ? 'method_not_allowed' : 'not_found', $methodSeen ? 'این متد برای این مسیر مجاز نیست.' : 'مسیر پیدا نشد.');
