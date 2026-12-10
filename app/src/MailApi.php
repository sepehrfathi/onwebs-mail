<?php
/*
 * OnWebs Mail — domain/mailbox/alias/admin service layer.
 * The ONLY place that changes mail state. Used by the web admin UI (src/admin.php)
 * and the JSON API (src/api.php, for the hosting panel). Every method enforces:
 *   - tenant scope: a domain-scoped actor can only see/touch its own domain(s)
 *   - per-domain limits (mailboxes, total quota allocation, aliases)
 *   - audit logging + root-helper side effects (sieve, kick, purge, DKIM)
 * Errors are thrown as ApiError(code, Persian message, http status).
 */
declare(strict_types=1);

final class ApiError extends RuntimeException {
    public function __construct(public readonly string $codeName, string $message, public readonly int $http = 400) { parent::__construct($message); }
}

/** Who is acting. role super = all domains; role domain = only $domainIds. */
final class Actor {
    public function __construct(
        public readonly string $role,          // 'super' | 'domain'
        public readonly array $domainIds,      // ignored for super
        public readonly string $name,          // for the audit log
        public readonly ?int $adminId = null,  // admins.id when a human admin is logged in
    ) {
        if (!in_array($role, ['super', 'domain'], true)) throw new InvalidArgumentException('bad role');
    }
    public function isSuper(): bool { return $this->role === 'super'; }
    public function may(int $domainId): bool { return $this->isSuper() || in_array($domainId, $this->domainIds, true); }
}

final class MailApi {
    public function __construct(public readonly Actor $actor) {}

    // ------------------------------------------------------------ helpers
    private function audit(string $action, string $target, ?int $domainId): void {
        try {
            q('INSERT INTO audit_log(actor,role,domain_id,action,target,ip) VALUES(?,?,?,?,?,?)',
                [mb_substr($this->actor->name, 0, 320), $this->actor->role, $domainId, $action, mb_substr($target, 0, 300), client_ip()]);
        } catch (Throwable) {}
    }
    private static function fail(string $code, string $msg, int $http = 400): never { throw new ApiError($code, $msg, $http); }
    public function requireSuper(): void { if (!$this->actor->isSuper()) self::fail('forbidden', 'این کار فقط برای مدیر کل مجاز است.', 403); }
    private static function intIn(array $in, string $k, int $default = 0): int {
        $v = $in[$k] ?? $default;
        if (is_string($v)) $v = fa_digits_to_en(trim($v));
        if (!is_numeric($v)) self::fail('bad_input', "مقدار «{$k}» عدد نیست.");
        return max(0, (int)$v);
    }
    private static function strIn(array $in, string $k, int $max, string $default = ''): string {
        $v = $in[$k] ?? $default;
        if (!is_string($v)) self::fail('bad_input', "مقدار «{$k}» متن نیست.");
        return mb_substr(trim($v), 0, $max);
    }
    private static function boolIn(array $in, string $k, bool $default): bool {
        if (!array_key_exists($k, $in)) return $default;
        return in_array($in[$k], [true, 1, '1', 'true', 'on', 'yes'], true);
    }
    private static function pubMailbox(array $m, ?int $used = null): array {
        return ['id' => (int)$m['id'], 'email' => $m['email'], 'local' => $m['local_part'], 'name' => (string)$m['name'],
            'quota_mb' => (int)$m['quota_mb'], 'used_bytes' => (int)($used ?? $m['used'] ?? 0), 'active' => (bool)$m['active'],
            'vacation_active' => (bool)$m['vacation_active'], 'last_login_at' => $m['last_login_at'], 'created_at' => $m['created_at'] ?? null];
    }
    private static function pubDomain(array $d): array {
        $o = ['id' => (int)$d['id'], 'name' => $d['name'], 'active' => (bool)$d['active'],
            'limits' => ['max_mailboxes' => (int)$d['max_mailboxes'], 'max_quota_mb' => (int)$d['max_quota_mb'],
                'max_aliases' => (int)$d['max_aliases'], 'default_quota_mb' => (int)$d['default_quota_mb']],
            'note' => (string)$d['note'], 'created_at' => $d['created_at'] ?? null];
        $o += $o['limits']; // flat copies of the limits too (max_mailboxes, max_quota_mb, ...)
        foreach (['mailboxes', 'allocated_mb', 'aliases', 'admins', 'used_bytes', 'unlimited'] as $k) if (isset($d[$k])) $o['usage'][$k] = (int)$d[$k];
        return $o;
    }

    // ------------------------------------------------------------ tenant resolution (the only way to reach a row)
    /** Domain row by id or name, scope-checked. */
    public function domain(int|string $ref): array {
        $d = is_int($ref) || ctype_digit((string)$ref)
            ? q1('SELECT * FROM domains WHERE id=?', [(int)$ref])
            : q1('SELECT * FROM domains WHERE name=?', [strtolower(trim((string)$ref))]);
        if (!$d) self::fail('not_found', 'دامنه پیدا نشد.', 404);
        if (!$this->actor->may((int)$d['id'])) {
            $this->audit('denied.domain', (string)$d['name'], $this->actor->domainIds[0] ?? null);
            self::fail('forbidden', 'به این دامنه دسترسی ندارید.', 403);
        }
        return $d;
    }
    /** Mailbox row by id or email, scope-checked. */
    public function mailbox(int|string $ref): array {
        $m = is_int($ref) || ctype_digit((string)$ref)
            ? q1('SELECT * FROM mailboxes WHERE id=?', [(int)$ref])
            : q1('SELECT * FROM mailboxes WHERE email=?', [strtolower(trim((string)$ref))]);
        if (!$m) self::fail('not_found', 'صندوق پیدا نشد.', 404);
        $this->domain((int)$m['domain_id']);
        return $m;
    }
    public function alias(int|string $ref): array {
        $al = is_int($ref) || ctype_digit((string)$ref)
            ? q1('SELECT * FROM aliases WHERE id=?', [(int)$ref])
            : q1('SELECT * FROM aliases WHERE source=?', [strtolower(trim((string)$ref))]);
        if (!$al) self::fail('not_found', 'نشانی پیدا نشد.', 404);
        $this->domain((int)$al['domain_id']);
        return $al;
    }

    // ------------------------------------------------------------ domains
    public function stats(int $id): array {
        return array_map('intval', q1('SELECT (SELECT COUNT(*) FROM mailboxes WHERE domain_id=?) AS mailboxes,
                      (SELECT COALESCE(SUM(quota_mb),0) FROM mailboxes WHERE domain_id=?) AS allocated_mb,
                      (SELECT COUNT(*) FROM mailboxes WHERE domain_id=? AND quota_mb=0) AS unlimited,
                      (SELECT COUNT(*) FROM aliases a WHERE a.domain_id=? AND NOT EXISTS (SELECT 1 FROM mailboxes m WHERE m.email=a.source)) AS aliases,
                      (SELECT COUNT(*) FROM admins WHERE domain_id=?) AS admins,
                      (SELECT COALESCE(SUM(q.bytes),0) FROM quota_usage q JOIN mailboxes m ON m.email=q.username WHERE m.domain_id=?) AS used_bytes',
            [$id, $id, $id, $id, $id, $id]) ?? []);
    }

    /** Domains visible to the actor, with usage counters. */
    public function listDomains(): array {
        $sql = 'SELECT d.*, (SELECT COUNT(*) FROM mailboxes m WHERE m.domain_id=d.id) AS mailboxes,
                       (SELECT COALESCE(SUM(quota_mb),0) FROM mailboxes m WHERE m.domain_id=d.id) AS allocated_mb,
                       (SELECT COUNT(*) FROM aliases x WHERE x.domain_id=d.id AND NOT EXISTS (SELECT 1 FROM mailboxes m WHERE m.email=x.source)) AS aliases,
                       (SELECT COUNT(*) FROM admins x WHERE x.domain_id=d.id) AS admins,
                       (SELECT COALESCE(SUM(q.bytes),0) FROM quota_usage q JOIN mailboxes m ON m.email=q.username WHERE m.domain_id=d.id) AS used_bytes
                FROM domains d';
        if ($this->actor->isSuper()) return q("$sql ORDER BY d.name")->fetchAll();
        if (!$this->actor->domainIds) return [];
        $ph = implode(',', array_fill(0, count($this->actor->domainIds), '?'));
        return q("$sql WHERE d.id IN ($ph) ORDER BY d.name", $this->actor->domainIds)->fetchAll();
    }
    public function listDomainsPublic(): array { return array_map([self::class, 'pubDomain'], $this->listDomains()); }
    public function domainPublic(int|string $ref): array {
        $d = $this->domain($ref);
        return self::pubDomain($d + $this->stats((int)$d['id']));
    }

    /** limits: max_mailboxes, max_quota_mb, max_aliases, default_quota_mb (0 = unlimited), note */
    public function createDomain(string $name, array $in): array {
        $this->requireSuper();
        $name = strtolower(trim($name, " .\t"));
        if (str_starts_with($name, 'www.')) $name = substr($name, 4);
        if (function_exists('idn_to_ascii') && preg_match('/[^\x20-\x7e]/', $name)) $name = (string)idn_to_ascii($name);
        if (!valid_domain($name)) self::fail('bad_domain', 'نام دامنه درست نیست (مثال: example.ir).');
        if (qv('SELECT id FROM domains WHERE name=?', [$name])) self::fail('exists', 'این دامنه قبلاً اضافه شده است.', 409);
        q('INSERT INTO domains(name,active,max_mailboxes,max_aliases,max_quota_mb,default_quota_mb,note) VALUES(?,?,?,?,?,?,?)',
            [$name, 1, self::intIn($in, 'max_mailboxes'), self::intIn($in, 'max_aliases'), self::intIn($in, 'max_quota_mb'),
                self::intIn($in, 'default_quota_mb') ?: 1024, self::strIn($in, 'note', 250)]);
        $id = (int)db()->lastInsertId();
        $r = mailctl('setup-domain', $name);
        $this->audit('domain.create', $name, $id);
        return ['id' => $id, 'name' => $name, 'dkim_ok' => (bool)($r['ok'] ?? false)];
    }

    /** Partial update: only keys present in $in change. Limits are super-only. */
    public function updateDomain(int|string $ref, array $in): void {
        $this->requireSuper();
        $d = $this->domain($ref); $id = (int)$d['id'];
        $l = [];
        foreach (['max_mailboxes', 'max_aliases', 'max_quota_mb', 'default_quota_mb'] as $k) $l[$k] = array_key_exists($k, $in) ? self::intIn($in, $k) : (int)$d[$k];
        $st = $this->stats($id);
        if ($l['max_mailboxes'] > 0 && $l['max_mailboxes'] < $st['mailboxes']) self::fail('limit', 'این دامنه الان ' . fa_num($st['mailboxes']) . ' صندوق دارد؛ سقف نمی‌تواند کمتر باشد.', 409);
        if ($l['max_quota_mb'] > 0 && ($l['max_quota_mb'] < $st['allocated_mb'] || $st['unlimited'] > 0))
            self::fail('limit', 'حجم تخصیص‌داده‌شده (' . fa_mb($st['allocated_mb']) . ($st['unlimited'] ? ' + صندوق نامحدود' : '') . ') از سقف جدید بیشتر است؛ اول حجم صندوق‌ها را کم کنید.', 409);
        if ($l['max_aliases'] > 0 && $l['max_aliases'] < $st['aliases']) self::fail('limit', 'تعداد فورواردهای فعلی از سقف جدید بیشتر است.', 409);
        $active = self::boolIn($in, 'active', (bool)$d['active']);
        q('UPDATE domains SET max_mailboxes=?, max_aliases=?, max_quota_mb=?, default_quota_mb=?, note=?, active=? WHERE id=?',
            [$l['max_mailboxes'], $l['max_aliases'], $l['max_quota_mb'], $l['default_quota_mb'] ?: 1024,
                array_key_exists('note', $in) ? self::strIn($in, 'note', 250) : (string)$d['note'], $active ? 1 : 0, $id]);
        $this->audit('domain.update', $d['name'] . " mb={$l['max_mailboxes']} quota={$l['max_quota_mb']} al={$l['max_aliases']} active=" . (int)$active, $id);
    }

    /** $confirm must equal the domain name. Mail is kept 30 days on disk. */
    public function deleteDomain(int|string $ref, string $confirm): int {
        $this->requireSuper();
        $d = $this->domain($ref); $id = (int)$d['id'];
        if (strtolower(trim($confirm)) !== $d['name']) self::fail('confirm', 'برای حذف، نام دامنه را دقیق تایپ کنید.');
        $boxes = q('SELECT email FROM mailboxes WHERE domain_id=?', [$id])->fetchAll(PDO::FETCH_COLUMN);
        db()->beginTransaction();
        q('DELETE FROM aliases WHERE domain_id=?', [$id]);
        q('DELETE FROM mailboxes WHERE domain_id=?', [$id]);
        q('DELETE FROM admins WHERE domain_id=?', [$id]);
        q('DELETE FROM domains WHERE id=?', [$id]);
        db()->commit();
        foreach ($boxes as $e) mailctl('purge-mailbox', $e);
        mailctl('purge-domain', $d['name']);
        $this->audit('domain.delete', $d['name'] . ' (' . count($boxes) . ' mailboxes)', null);
        return count($boxes);
    }

    public function regenerateDkim(int|string $ref): bool {
        $this->requireSuper();
        $d = $this->domain($ref);
        return (bool)(mailctl('setup-domain', $d['name'])['ok'] ?? false);
    }
    public function refreshUsage(int|string $ref): void { $d = $this->domain($ref); mailctl('usage', $d['name']); }

    /** DNS records the client must publish: [type, host, value, note]. */
    public function dnsRecords(int|string $ref): array {
        $d = $this->domain($ref);
        $r = mailctl('dkim', $d['name']);
        $dkim = ($r['ok'] ?? false) && ($r['dkim'] ?? '') !== '' ? $r['dkim'] : null;
        $host = (string)cfg('mail_host', 'localhost'); $ip = (string)cfg('server_ip', '');
        $rec = [
            ['type' => 'MX', 'host' => '@', 'value' => $host, 'priority' => 10, 'note' => 'اولویت 10'],
            ['type' => 'TXT', 'host' => '@', 'value' => 'v=spf1 mx a:' . $host . ($ip ? ' ip4:' . $ip : '') . ' ~all', 'note' => 'SPF'],
            ['type' => 'TXT', 'host' => '_dmarc', 'value' => 'v=DMARC1; p=quarantine; adkim=r; aspf=r; pct=100', 'note' => 'DMARC'],
        ];
        if ($dkim) $rec[] = ['type' => 'TXT', 'host' => 'onwebs1._domainkey', 'value' => $dkim, 'note' => 'DKIM'];
        $rec[] = ['type' => 'CNAME', 'host' => 'autoconfig', 'value' => $host, 'note' => 'اختیاری: تنظیم خودکار Thunderbird'];
        $rec[] = ['type' => 'CNAME', 'host' => 'webmail', 'value' => (string)parse_url((string)cfg('webmail_url'), PHP_URL_HOST), 'note' => 'اختیاری: وب‌میل با دامنه‌ی خود مشتری (نیاز به SSL جدا)'];
        foreach ($rec as &$r) $r['name'] = $r['host'];
        unset($r);
        return $rec;
    }

    public function log(?int $domainId = null, int $limit = 200): array {
        $limit = max(1, min(1000, $limit));
        if ($domainId !== null) { $this->domain($domainId); return q("SELECT * FROM audit_log WHERE domain_id=? ORDER BY id DESC LIMIT $limit", [$domainId])->fetchAll(); }
        $this->requireSuper();
        return q("SELECT l.*, d.name AS domain FROM audit_log l LEFT JOIN domains d ON d.id=l.domain_id ORDER BY l.id DESC LIMIT $limit")->fetchAll();
    }

    // ------------------------------------------------------------ mailboxes
    public function quotaProblem(array $d, int $quotaMb, int $excludeId = 0): ?string {
        if ($quotaMb < 0 || $quotaMb > 1048576) return 'حجم نامعتبر است.';
        $total = (int)$d['max_quota_mb'];
        if ($total > 0) {
            if ($quotaMb === 0) return 'برای این دامنه سقف کل تعیین شده؛ حجم صندوق نمی‌تواند نامحدود باشد.';
            $used = (int)qv('SELECT COALESCE(SUM(quota_mb),0) FROM mailboxes WHERE domain_id=? AND id<>?', [$d['id'], $excludeId]);
            if ($used + $quotaMb > $total) return 'از سقف کل دامنه بیشتر می‌شود. باقی‌مانده‌ی قابل تخصیص: ' . fa_mb(max(0, $total - $used));
        }
        return null;
    }

    public function listMailboxes(int|string $ref): array {
        $d = $this->domain($ref);
        return q('SELECT m.*, COALESCE(q.bytes,0) AS used FROM mailboxes m LEFT JOIN quota_usage q ON q.username=m.email WHERE m.domain_id=? ORDER BY m.local_part', [$d['id']])->fetchAll();
    }
    public function listMailboxesPublic(int|string $ref): array { return array_map(fn($m) => self::pubMailbox($m), $this->listMailboxes($ref)); }
    public function mailboxPublic(int|string $ref): array {
        $m = $this->mailbox($ref);
        $o = self::pubMailbox($m, (int)qv('SELECT bytes FROM quota_usage WHERE username=?', [$m['email']]));
        $fw = q1('SELECT destination, active FROM aliases WHERE source=?', [$m['email']]);
        $dest = $fw ? array_values(array_filter(explode(',', (string)$fw['destination']))) : [];
        $o['forward'] = ['to' => array_values(array_filter($dest, fn($x) => $x !== $m['email'])), 'keep_copy' => in_array($m['email'], $dest, true) || !$dest, 'active' => (bool)($fw['active'] ?? false)];
        $o['vacation'] = ['active' => (bool)$m['vacation_active'], 'subject' => (string)$m['vacation_subject'], 'body' => (string)$m['vacation_body'], 'start' => $m['vacation_start'], 'end' => $m['vacation_end']];
        return $o;
    }

    /** Returns ['email', 'password' => string if generated else null]. Generated password is never stored in clear. */
    public function createMailbox(int|string $domainRef, string $local, string $name = '', ?int $quotaMb = null, string $password = ''): array {
        $d = $this->domain($domainRef); $id = (int)$d['id'];
        $local = strtolower(trim($local));
        $quota = $quotaMb ?? (int)$d['default_quota_mb'];
        $gen = $password === '';
        if ($gen) $password = gen_password();
        $email = "$local@{$d['name']}";
        $st = $this->stats($id);
        if (!valid_local($local)) self::fail('bad_local', 'نام صندوق فقط حروف انگلیسی کوچک، عدد و . - _ (مثال: info).');
        if (qv('SELECT id FROM mailboxes WHERE email=?', [$email]) || qv('SELECT id FROM aliases WHERE source=?', [$email])) self::fail('exists', 'این نشانی قبلاً استفاده شده است.', 409);
        if ((int)$d['max_mailboxes'] > 0 && $st['mailboxes'] >= (int)$d['max_mailboxes']) self::fail('limit', 'به سقف تعداد صندوق‌های این دامنه (' . fa_num($d['max_mailboxes']) . ') رسیده‌اید.', 409);
        if ($p = $this->quotaProblem($d, $quota)) self::fail('quota', $p, 409);
        if (!$gen && ($p = password_problem($password, $email))) self::fail('weak_password', $p);
        q('INSERT INTO mailboxes(domain_id,local_part,email,password,name,quota_mb,password_changed_at) VALUES(?,?,?,?,?,?,NOW())',
            [$id, $local, $email, mail_password_hash($password), mb_substr(trim($name), 0, 100), $quota]);
        $this->audit('mailbox.create', $email, $id);
        return ['email' => $email, 'password' => $gen ? $password : null];
    }

    /** Partial: keys name, quota_mb, active. */
    public function updateMailbox(int|string $ref, array $in): void {
        $m = $this->mailbox($ref); $d = $this->domain((int)$m['domain_id']);
        $quota = array_key_exists('quota_mb', $in) ? self::intIn($in, 'quota_mb') : (int)$m['quota_mb'];
        if ($quota !== (int)$m['quota_mb'] && ($p = $this->quotaProblem($d, $quota, (int)$m['id']))) self::fail('quota', $p, 409);
        $active = self::boolIn($in, 'active', (bool)$m['active']);
        $name = array_key_exists('name', $in) ? self::strIn($in, 'name', 100) : (string)$m['name'];
        q('UPDATE mailboxes SET name=?, quota_mb=?, active=? WHERE id=?', [$name, $quota, $active ? 1 : 0, $m['id']]);
        if (!$active && $m['active']) mailctl('kick', $m['email']);
        mailctl('sieve', $m['email']);
        $this->audit('mailbox.update', $m['email'] . " quota={$quota}MB active=" . (int)$active, (int)$d['id']);
    }

    /** Empty $password = generate. Returns the generated password (or null). Kicks open sessions. */
    public function setMailboxPassword(int|string $ref, string $password = ''): ?string {
        $m = $this->mailbox($ref);
        $gen = $password === '';
        if ($gen) $password = gen_password();
        elseif ($p = password_problem($password, $m['email'])) self::fail('weak_password', $p);
        q('UPDATE mailboxes SET password=?, password_changed_at=NOW() WHERE id=?', [mail_password_hash($password), $m['id']]);
        mailctl('kick', $m['email']);
        $this->audit('mailbox.password', $m['email'], (int)$m['domain_id']);
        return $gen ? $password : null;
    }

    /** $to = [] turns forwarding off. $keepCopy keeps a copy in the mailbox. */
    public function setForward(int|string $ref, array $to, bool $keepCopy = true): void {
        $m = $this->mailbox($ref);
        $dest = self::cleanDestinations($to);
        $exists = q1('SELECT * FROM aliases WHERE source=?', [$m['email']]);
        if (!$dest) { if ($exists) q('DELETE FROM aliases WHERE id=?', [$exists['id']]); }
        else {
            $dest = array_values(array_filter($dest, fn($x) => $x !== $m['email']));
            if ($keepCopy) array_unshift($dest, $m['email']);
            $val = implode(',', $dest);
            if ($exists) q('UPDATE aliases SET destination=?, active=1 WHERE id=?', [$val, $exists['id']]);
            else q('INSERT INTO aliases(domain_id,source,destination) VALUES(?,?,?)', [$m['domain_id'], $m['email'], $val]);
        }
        mailctl('sieve', $m['email']);
        $this->audit('mailbox.forward', $m['email'] . ' -> ' . implode(',', $dest), (int)$m['domain_id']);
    }

    /** Dates are Gregorian YYYY-MM-DD or null. */
    public function setVacation(int|string $ref, bool $on, string $subject, string $body, ?string $start, ?string $end): void {
        $m = $this->mailbox($ref);
        if ($err = vacation_store($m['email'], $on, $subject, $body, $start, $end)) self::fail('bad_input', $err);
        $this->audit('mailbox.vacation', $m['email'], (int)$m['domain_id']);
    }

    public function deleteMailbox(int|string $ref, ?string $confirm = null): void {
        $m = $this->mailbox($ref);
        if ($confirm !== null && strtolower(trim($confirm)) !== $m['email']) self::fail('confirm', 'برای حذف، نشانی صندوق را دقیق تایپ کنید.');
        q('DELETE FROM aliases WHERE source=?', [$m['email']]);
        q('DELETE FROM mailboxes WHERE id=?', [$m['id']]);
        mailctl('purge-mailbox', $m['email']);
        $this->audit('mailbox.delete', $m['email'], (int)$m['domain_id']);
    }

    // ------------------------------------------------------------ aliases / forwarders
    /** Accepts array or "a@x, b@y" string. Returns unique lowercase valid list. */
    public static function cleanDestinations(array|string $in): array {
        $parts = is_array($in) ? $in : (preg_split('/[\s,;،؛]+/u', $in) ?: []);
        $out = [];
        foreach ($parts as $e) {
            if (!is_string($e)) self::fail('bad_input', 'مقصد نامعتبر است.');
            $e = strtolower(trim($e));
            if ($e === '') continue;
            if (!valid_any_email($e)) self::fail('bad_email', "نشانی «{$e}» درست نیست.");
            $out[$e] = true;
        }
        if (count($out) > 20) self::fail('bad_input', 'حداکثر ۲۰ مقصد.');
        return array_keys($out);
    }

    /** Aliases that are not a mailbox's own forward. */
    public function listAliases(int|string $ref): array {
        $d = $this->domain($ref);
        return q('SELECT a.id, a.source, a.destination, a.active, a.created_at, (m.id IS NOT NULL) AS is_mailbox_forward
                  FROM aliases a LEFT JOIN mailboxes m ON m.email=a.source WHERE a.domain_id=? ORDER BY a.source', [$d['id']])->fetchAll();
    }
    public function listAliasesPublic(int|string $ref): array {
        return array_map(fn($a) => ['id' => (int)$a['id'], 'source' => $a['source'], 'to' => array_values(array_filter(explode(',', (string)$a['destination']))),
            'active' => (bool)$a['active'], 'mailbox_forward' => (bool)$a['is_mailbox_forward']], $this->listAliases($ref));
    }

    public function createAlias(int|string $domainRef, string $local, array|string $to): string {
        $d = $this->domain($domainRef);
        $local = strtolower(trim($local));
        $src = "$local@{$d['name']}";
        $dest = self::cleanDestinations($to);
        if (!valid_local($local)) self::fail('bad_local', 'نام نشانی درست نیست.');
        if (!$dest) self::fail('bad_input', 'دست‌کم یک مقصد وارد کنید.');
        if (qv('SELECT id FROM aliases WHERE source=?', [$src])) self::fail('exists', 'برای این نشانی قبلاً فوروارد تعریف شده است؛ همان را ویرایش کنید.', 409);
        if (qv('SELECT id FROM mailboxes WHERE email=?', [$src])) self::fail('exists', 'این نشانی یک صندوق است؛ فوروارد آن را از صفحه‌ی همان صندوق تنظیم کنید.', 409);
        if ((int)$d['max_aliases'] > 0 && $this->stats((int)$d['id'])['aliases'] >= (int)$d['max_aliases']) self::fail('limit', 'به سقف تعداد فورواردهای این دامنه رسیده‌اید.', 409);
        q('INSERT INTO aliases(domain_id,source,destination) VALUES(?,?,?)', [$d['id'], $src, implode(',', $dest)]);
        $this->resieve($d, $dest);
        $this->audit('alias.create', "$src -> " . implode(',', $dest), (int)$d['id']);
        return $src;
    }
    public function updateAlias(int|string $ref, array|string $to, bool $active = true): void {
        $al = $this->alias($ref); $d = $this->domain((int)$al['domain_id']);
        $dest = self::cleanDestinations($to);
        if (!$dest) self::fail('bad_input', 'دست‌کم یک مقصد وارد کنید.');
        q('UPDATE aliases SET destination=?, active=? WHERE id=?', [implode(',', $dest), $active ? 1 : 0, $al['id']]);
        $this->resieve($d, array_merge($dest, explode(',', (string)$al['destination'])));
        $this->audit('alias.update', $al['source'] . ' -> ' . implode(',', $dest), (int)$d['id']);
    }
    public function deleteAlias(int|string $ref): void {
        $al = $this->alias($ref); $d = $this->domain((int)$al['domain_id']);
        q('DELETE FROM aliases WHERE id=?', [$al['id']]);
        $this->resieve($d, explode(',', (string)$al['destination']));
        $this->audit('alias.delete', $al['source'], (int)$d['id']);
    }
    /** vacation scripts list the addresses that reach a mailbox, so re-render local targets */
    private function resieve(array $d, array $dest): void {
        foreach (array_unique($dest) as $x) if (str_ends_with($x, '@' . $d['name'])) mailctl('sieve', $x);
    }

    // ------------------------------------------------------------ admins (accounts for the mail admin panel)
    public function listAdmins(int|string|null $domainRef = null): array {
        if ($domainRef === null) {
            $this->requireSuper();
            return q('SELECT a.id, a.username, a.role, a.domain_id, a.name, a.active, a.last_login_at, a.created_at, d.name AS domain
                      FROM admins a LEFT JOIN domains d ON d.id=a.domain_id ORDER BY a.role DESC, d.name, a.username')->fetchAll();
        }
        $d = $this->domain($domainRef);
        return q('SELECT id, username, role, domain_id, name, active, last_login_at, created_at FROM admins WHERE domain_id=? ORDER BY username', [$d['id']])->fetchAll();
    }
    public function admin(int|string $ref): array {
        $t = is_int($ref) || ctype_digit((string)$ref) ? q1('SELECT * FROM admins WHERE id=?', [(int)$ref]) : q1('SELECT * FROM admins WHERE username=?', [strtolower(trim((string)$ref))]);
        if (!$t) self::fail('not_found', 'مدیر پیدا نشد.', 404);
        if ($t['role'] === 'super' || !$t['domain_id']) $this->requireSuper(); else $this->domain((int)$t['domain_id']);
        return $t;
    }
    /** role 'super': super actor only. role 'domain': needs $domainRef in the actor's scope. Returns generated password or null. */
    public function createAdmin(string $role, int|string|null $domainRef, string $username, string $name = '', string $password = ''): ?string {
        $role = $role === 'super' ? 'super' : 'domain';
        if ($role === 'super') $this->requireSuper();   // domain actors may add admins for their own domain only (scope checked below)
        $did = $role === 'domain' ? (int)$this->domain($domainRef ?? 0)['id'] : null;
        $u = strtolower(trim($username));
        $gen = $password === '';
        if ($gen) $password = gen_password();
        if (!preg_match('/^[a-z0-9][a-z0-9._@-]{2,63}$/', $u)) self::fail('bad_username', 'نام کاربری: ۳ تا ۶۴ نویسه‌ی انگلیسی کوچک، عدد یا . _ - @');
        if (qv('SELECT id FROM admins WHERE username=?', [$u])) self::fail('exists', 'این نام کاربری وجود دارد.', 409);
        if (!$gen && ($p = password_problem($password, $u))) self::fail('weak_password', $p);
        q('INSERT INTO admins(username,password_hash,role,domain_id,name) VALUES(?,?,?,?,?)', [$u, admin_hash($password), $role, $did, mb_substr(trim($name), 0, 100)]);
        $this->audit('admin.create', "$u ($role)", $did);
        return $gen ? $password : null;
    }
    public function resetAdminPassword(int|string $ref): string {
        $this->requireSuper();
        $t = $this->admin($ref);
        $pw = gen_password();
        q('UPDATE admins SET password_hash=? WHERE id=?', [admin_hash($pw), $t['id']]);
        $this->audit('admin.password', $t['username'], $t['domain_id'] ? (int)$t['domain_id'] : null);
        return $pw;
    }
    private function guardAdminRemoval(array $t): void {
        if ($this->actor->adminId !== null && (int)$t['id'] === $this->actor->adminId) self::fail('self', 'نمی‌توانید حساب خودتان را غیرفعال یا حذف کنید.', 409);
        if ($t['role'] === 'super' && (int)qv("SELECT COUNT(*) FROM admins WHERE role='super' AND active=1 AND id<>?", [$t['id']]) === 0) self::fail('last_super', 'دست‌کم یک مدیر کل فعال باید بماند.', 409);
    }
    public function setAdminActive(int|string $ref, ?bool $active = null): bool {
        $this->requireSuper();
        $t = $this->admin($ref); $this->guardAdminRemoval($t);
        $new = $active ?? !$t['active'];
        q('UPDATE admins SET active=? WHERE id=?', [$new ? 1 : 0, $t['id']]);
        $this->audit('admin.toggle', $t['username'] . ' active=' . (int)$new, $t['domain_id'] ? (int)$t['domain_id'] : null);
        return $new;
    }
    public function deleteAdmin(int|string $ref): void {
        $this->requireSuper();
        $t = $this->admin($ref); $this->guardAdminRemoval($t);
        q('DELETE FROM admins WHERE id=?', [$t['id']]);
        $this->audit('admin.delete', $t['username'], $t['domain_id'] ? (int)$t['domain_id'] : null);
    }

    /** One-time login link (60 s) into the mail admin panel as a DOMAIN admin the actor may manage. */
    public function ssoTicket(int|string $adminRef): array {
        $t = $this->admin($adminRef);
        if ($t['role'] !== 'domain') self::fail('forbidden', 'ورود یک‌باره فقط برای مدیر دامنه است.', 403);
        if (!$t['active']) self::fail('inactive', 'این حساب غیرفعال است.', 409);
        $tok = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        q('DELETE FROM sso_tickets WHERE expires_at < NOW()');
        q('INSERT INTO sso_tickets(token_hash, admin_id, expires_at, created_by) VALUES(?,?,DATE_ADD(NOW(), INTERVAL 60 SECOND),?)', [hash('sha256', $tok), $t['id'], mb_substr($this->actor->name, 0, 100)]);
        $this->audit('admin.sso_issue', $t['username'], (int)$t['domain_id']);
        return ['url' => rtrim((string)cfg('webmail_url'), '/') . '/admin/sso?t=' . $tok, 'expires_in' => 60];
    }
}

/** Shared by the webmail user settings and MailApi::setVacation. Dates Gregorian Y-m-d or null. */
function vacation_store(string $email, bool $on, string $subject, string $body, ?string $start, ?string $end): ?string {
    foreach ([$start, $end] as $x) if ($x !== null && $x !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $x)) return 'تاریخ نامعتبر است (YYYY-MM-DD).';
    $start = $start ?: null; $end = $end ?: null;
    if ($start && $end && $end < $start) return 'تاریخ پایان باید بعد از تاریخ شروع باشد.';
    if ($on && trim($body) === '') return 'متن پاسخ خودکار را بنویسید.';
    if (mb_strlen($body) > 5000 || mb_strlen($subject) > 200) return 'متن خیلی بلند است.';
    q('UPDATE mailboxes SET vacation_active=?, vacation_subject=?, vacation_body=?, vacation_start=?, vacation_end=? WHERE email=?',
        [$on ? 1 : 0, mb_substr(str_replace(["\r", "\n"], ' ', $subject), 0, 200), $body, $start, $end, $email]);
    $r = mailctl('sieve', $email);
    if (!($r['ok'] ?? false)) return 'تنظیم پاسخ خودکار روی سرور انجام نشد.';
    return null;
}
