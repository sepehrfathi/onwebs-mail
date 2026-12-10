<?php
/*
 * Minimal IMAP4rev1 client for OnWebs Mail (Dovecot on localhost). No ext-imap.
 * Supports literals, LITERAL+, UIDPLUS, MOVE, SORT, LIST-STATUS, QUOTA.
 */
declare(strict_types=1);

final class ImapError extends RuntimeException {}

final class Imap {
    private $s = null;
    private int $tag = 0;
    public array $caps = [];
    public ?string $selected = null;
    public array $selInfo = [];

    public function __construct(private string $host, private int $port, private bool $ssl = true) {}

    public function connect(): void {
        $ctx = stream_context_create(['ssl' => ['verify_peer' => false, 'verify_peer_name' => false, 'allow_self_signed' => true]]);
        $this->s = @stream_socket_client(($this->ssl ? 'ssl://' : 'tcp://') . $this->host . ':' . $this->port, $en, $es, 10, STREAM_CLIENT_CONNECT, $ctx);
        if (!$this->s) throw new ImapError('connect failed');
        stream_set_timeout($this->s, 60);
        $greet = $this->readLine();
        if (!str_starts_with($greet, '* OK')) throw new ImapError('bad greeting');
    }

    /** Send the end-user IP to Dovecot (trusted network) so logs/fail2ban see the real address. */
    public function id(string $ip): void {
        $this->cmd('ID ("name" "OnWebs Webmail" "x-originating-ip" ' . $this->quote($ip) . ')');
    }

    public function login(string $user, string $pass): bool {
        try { $this->cmd('LOGIN ' . $this->literal($user) . ' ' . $this->literal($pass)); }
        catch (ImapError) { return false; }
        return true;
    }

    public function logout(): void {
        if ($this->s) { try { $this->cmd('LOGOUT'); } catch (Throwable) {} @fclose($this->s); $this->s = null; }
    }

    // ---------- low level ----------
    private function write(string $d): void {
        $len = strlen($d); $off = 0;
        while ($off < $len) {
            $w = fwrite($this->s, substr($d, $off, 65536));
            if ($w === false || $w === 0) throw new ImapError('write failed');
            $off += $w;
        }
    }
    private function readLine(): string {
        $l = fgets($this->s);
        if ($l === false) throw new ImapError('connection closed');
        return $l;
    }
    private function readBytes(int $n): string {
        $buf = '';
        while (strlen($buf) < $n) {
            $c = fread($this->s, min(65536, $n - strlen($buf)));
            if ($c === false || $c === '') { if (feof($this->s)) throw new ImapError('connection closed'); continue; }
            $buf .= $c;
        }
        return $buf;
    }
    /** Read one logical response line including any literals, raw. */
    private function readLogical(): string {
        $out = '';
        while (true) {
            $l = $this->readLine();
            $out .= $l;
            if (preg_match('/\{(\d+)\}\r\n$/', $l, $m)) { $out .= $this->readBytes((int)$m[1]); continue; }
            return $out;
        }
    }
    public function quote(string $s): string {
        if (preg_match('/[\r\n\x00\x80-\xff]/', $s)) return $this->literal($s);
        return '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $s) . '"';
    }
    public function literal(string $s): string { return '{' . strlen($s) . "+}\r\n" . $s; }   // LITERAL+ (Dovecot)

    /** Run a command; returns list of parsed untagged responses. Throws on NO/BAD. */
    public function cmd(string $command, ?string &$tagged = null): array {
        if (!$this->s) throw new ImapError('not connected');
        $t = 'A' . (++$this->tag);
        $this->write("$t $command\r\n");
        $untagged = [];
        while (true) {
            $line = $this->readLogical();
            if (str_starts_with($line, "$t ")) {
                $tagged = rtrim(substr($line, strlen($t) + 1));
                if (!str_starts_with($tagged, 'OK')) throw new ImapError($tagged);
                return $untagged;
            }
            if (str_starts_with($line, '* ')) { $i = 2; $untagged[] = $this->parseList(rtrim($line, "\r\n") . ' ', $i, true); }
            // continuation (+) never expected: we only use LITERAL+
        }
    }

    // ---------- parser ----------
    private function parseList(string $s, int &$i, bool $top = false): array {
        $out = []; $n = strlen($s);
        while ($i < $n) {
            $c = $s[$i];
            if ($c === ' ' || $c === "\r" || $c === "\n") { $i++; continue; }
            if ($c === ')') { $i++; if (!$top) return $out; continue; }
            if ($c === '(') { $i++; $out[] = $this->parseList($s, $i); continue; }
            if ($c === '"') {
                $i++; $v = '';
                while ($i < $n && $s[$i] !== '"') { if ($s[$i] === '\\' && $i + 1 < $n) $i++; $v .= $s[$i++]; }
                $i++; $out[] = $v; continue;
            }
            if ($c === '{') {
                $j = strpos($s, '}', $i);
                $len = (int)substr($s, $i + 1, $j - $i - 1);
                $i = $j + 3;   // skip }\r\n
                $out[] = substr($s, $i, $len); $i += $len; continue;
            }
            // atom (may contain [...] with spaces, e.g. BODY[HEADER.FIELDS (FROM)])
            $v = '';
            while ($i < $n) {
                $c = $s[$i];
                if ($c === '[') { $j = strpos($s, ']', $i); if ($j === false) $j = $n - 1; $v .= substr($s, $i, $j - $i + 1); $i = $j + 1; continue; }
                if ($c === ' ' || $c === '(' || $c === ')' || $c === "\r" || $c === "\n") break;
                $v .= $c; $i++;
            }
            $out[] = ($v === 'NIL') ? null : $v;
        }
        return $out;
    }
    private static function pairs(array $l): array {
        $o = [];
        for ($k = 0; $k + 1 < count($l); $k += 2) $o[strtoupper((string)$l[$k])] = $l[$k + 1];
        return $o;
    }

    // ---------- folders ----------
    public static function utf7(string $utf8): string { return mb_convert_encoding($utf8, 'UTF7-IMAP', 'UTF-8'); }
    public static function unutf7(string $s): string { return mb_convert_encoding($s, 'UTF-8', 'UTF7-IMAP'); }

    /** @return array<int, array{name:string, display:string, delim:string, flags:array, messages:int, unseen:int}> */
    public function folders(): array {
        $r = $this->cmd('LIST "" "*" RETURN (SUBSCRIBED STATUS (MESSAGES UNSEEN))');
        $list = []; $status = [];
        foreach ($r as $u) {
            if (($u[0] ?? '') === 'LIST') {
                $flags = array_map('strtolower', (array)$u[1]);
                if (in_array('\\noselect', $flags, true) || in_array('\\nonexistent', $flags, true)) continue;
                $list[(string)$u[3]] = ['name' => (string)$u[3], 'delim' => (string)$u[2], 'flags' => $flags];
            } elseif (($u[0] ?? '') === 'STATUS') {
                $status[(string)$u[1]] = self::pairs((array)$u[2]);
            }
        }
        foreach ($list as $k => &$f) {
            $f['messages'] = (int)($status[$k]['MESSAGES'] ?? 0);
            $f['unseen'] = (int)($status[$k]['UNSEEN'] ?? 0);
            $f['display'] = self::unutf7($k);
        }
        unset($f);
        $order = ['INBOX' => 0, 'Drafts' => 1, 'Sent' => 2, 'Junk' => 3, 'Trash' => 4];
        uasort($list, fn($a, $b) => [($order[$a['name']] ?? 9), $a['display']] <=> [($order[$b['name']] ?? 9), $b['display']]);
        return array_values($list);
    }
    public function create(string $name): void { $this->cmd('CREATE ' . $this->quote(self::utf7($name))); $this->cmd('SUBSCRIBE ' . $this->quote(self::utf7($name))); }
    public function rename(string $from, string $to): void {
        $this->cmd('RENAME ' . $this->quote($from) . ' ' . $this->quote(self::utf7($to)));
        try { $this->cmd('UNSUBSCRIBE ' . $this->quote($from)); } catch (ImapError) {}
        $this->cmd('SUBSCRIBE ' . $this->quote(self::utf7($to)));
    }
    public function delete(string $name): void {
        if ($this->selected === $name) { $this->cmd('UNSELECT'); $this->selected = null; }
        $this->cmd('DELETE ' . $this->quote($name));
        try { $this->cmd('UNSUBSCRIBE ' . $this->quote($name)); } catch (ImapError) {}
    }

    public function select(string $folder, bool $readonly = false): array {
        if ($this->selected === $folder) return $this->selInfo;
        $r = $this->cmd(($readonly ? 'EXAMINE ' : 'SELECT ') . $this->quote($folder));
        $info = ['exists' => 0];
        foreach ($r as $u) if (isset($u[1]) && strtoupper((string)$u[1]) === 'EXISTS') $info['exists'] = (int)$u[0];
        $this->selected = $folder; $this->selInfo = $info;
        return $info;
    }

    // ---------- messages ----------
    /** UIDs newest first. $criteria is a raw IMAP search key string built by searchKey(). */
    public function sortedUids(string $criteria = 'ALL'): array {
        $r = $this->cmd('UID SORT (REVERSE ARRIVAL) UTF-8 ' . $criteria);
        foreach ($r as $u) if (($u[0] ?? '') === 'SORT') return array_map('intval', array_slice($u, 1));
        return [];
    }
    public function searchKey(string $q, string $field = 'TEXT'): string {
        $field = in_array($field, ['TEXT', 'FROM', 'TO', 'SUBJECT', 'BODY'], true) ? $field : 'TEXT';
        if ($field === 'TEXT') // header-ish fields OR body: TEXT is slow but complete
            return 'OR OR FROM ' . $this->literal($q) . ' SUBJECT ' . $this->literal($q) . ' OR TO ' . $this->literal($q) . ' BODY ' . $this->literal($q);
        return $field . ' ' . $this->literal($q);
    }

    /** Envelope-ish summary for list view. */
    public function summaries(array $uids): array {
        if (!$uids) return [];
        $r = $this->cmd('UID FETCH ' . implode(',', $uids) . ' (UID FLAGS INTERNALDATE RFC822.SIZE BODY.PEEK[HEADER.FIELDS (FROM TO CC SUBJECT DATE CONTENT-TYPE)])');
        $out = [];
        foreach ($r as $u) {
            if (($u[1] ?? '') !== 'FETCH' || !is_array($u[2] ?? null)) continue;
            $p = self::pairs($u[2]);
            $hdr = '';
            foreach ($p as $k => $v) if (str_starts_with($k, 'BODY[HEADER')) $hdr = (string)$v;
            $h = Mime::parseHeaders($hdr);
            $uid = (int)$p['UID'];
            $ct = strtolower(Mime::headerValue($h, 'content-type'));
            $out[$uid] = [
                'uid' => $uid,
                'flags' => array_map('strtolower', (array)($p['FLAGS'] ?? [])),
                'date' => strtotime((string)($p['INTERNALDATE'] ?? '')) ?: 0,
                'size' => (int)($p['RFC822.SIZE'] ?? 0),
                'from' => Mime::addressList(Mime::headerValue($h, 'from')),
                'to' => Mime::addressList(Mime::headerValue($h, 'to')),
                'subject' => Mime::decodeHeader(Mime::headerValue($h, 'subject')),
                'attach' => str_starts_with($ct, 'multipart/mixed') || str_starts_with($ct, 'application/'),
            ];
        }
        $sorted = [];
        foreach ($uids as $id) if (isset($out[$id])) $sorted[] = $out[$id];
        return $sorted;
    }

    public function fetchRaw(int $uid): ?array {
        $r = $this->cmd("UID FETCH $uid (UID FLAGS INTERNALDATE BODY.PEEK[])");
        foreach ($r as $u) {
            if (($u[1] ?? '') !== 'FETCH') continue;
            $p = self::pairs((array)$u[2]);
            if ((int)($p['UID'] ?? 0) !== $uid) continue;
            return ['raw' => (string)($p['BODY[]'] ?? ''), 'flags' => array_map('strtolower', (array)($p['FLAGS'] ?? [])), 'date' => strtotime((string)($p['INTERNALDATE'] ?? '')) ?: 0];
        }
        return null;
    }

    public function store(array $uids, string $op, array $flags): void {
        if (!$uids) return;
        $this->cmd('UID STORE ' . implode(',', array_map('intval', $uids)) . ' ' . $op . 'FLAGS.SILENT (' . implode(' ', $flags) . ')');
    }
    public function move(array $uids, string $to): void {
        if (!$uids) return;
        $this->cmd('UID MOVE ' . implode(',', array_map('intval', $uids)) . ' ' . $this->quote($to));
    }
    public function expungeUids(array $uids): void {
        if (!$uids) return;
        $this->store($uids, '+', ['\\Deleted']);
        $this->cmd('UID EXPUNGE ' . implode(',', array_map('intval', $uids)));
    }
    public function emptyFolder(string $folder): void {
        $this->select($folder);
        if (($this->selInfo['exists'] ?? 0) > 0) { $this->cmd('STORE 1:* +FLAGS.SILENT (\\Deleted)'); $this->cmd('EXPUNGE'); }
    }
    public function append(string $folder, string $msg, array $flags = []): ?int {
        $this->cmd('APPEND ' . $this->quote($folder) . ' (' . implode(' ', $flags) . ') ' . $this->literal($msg), $tagged);
        if (preg_match('/APPENDUID \d+ (\d+)/', (string)$tagged, $m)) return (int)$m[1];
        return null;
    }
    /** @return array{used:int,limit:int}|null in bytes; limit 0 = unlimited */
    public function quota(): ?array {
        try { $r = $this->cmd('GETQUOTAROOT INBOX'); } catch (ImapError) { return null; }
        foreach ($r as $u) {
            if (($u[0] ?? '') === 'QUOTA' && is_array($u[2] ?? null)) {
                $l = $u[2];
                for ($k = 0; $k + 2 < count($l) + 1; $k += 3) {
                    if (strtoupper((string)($l[$k] ?? '')) === 'STORAGE') return ['used' => (int)$l[$k + 1] * 1024, 'limit' => (int)$l[$k + 2] * 1024];
                }
            }
        }
        return ['used' => 0, 'limit' => 0];
    }
}
