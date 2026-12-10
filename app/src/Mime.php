<?php
/*
 * MIME parse/build for OnWebs Mail. Handles multipart trees, QP/base64, RFC 2047 words,
 * RFC 2231 parameters, legacy charsets (windows-1256 etc.).
 */
declare(strict_types=1);

final class Mime {
    // ---------------- headers ----------------
    /** @return array<string, string[]> lowercase name => raw (unfolded) values */
    public static function parseHeaders(string $raw): array {
        $raw = preg_replace("/\r?\n[ \t]+/", ' ', str_replace("\r\n", "\n", $raw));
        $h = [];
        foreach (explode("\n", (string)$raw) as $line) {
            $p = strpos($line, ':');
            if ($p === false || $p === 0) continue;
            $h[strtolower(trim(substr($line, 0, $p)))][] = trim(substr($line, $p + 1));
        }
        return $h;
    }
    public static function headerValue(array $h, string $name): string { return (string)($h[strtolower($name)][0] ?? ''); }

    public static function toUtf8(string $s, string $charset): string {
        $cs = strtolower(trim($charset, " \"'"));
        if ($cs === '' || $cs === 'utf-8' || $cs === 'utf8' || $cs === 'us-ascii' || $cs === 'ascii') {
            return mb_check_encoding($s, 'UTF-8') ? $s : mb_convert_encoding($s, 'UTF-8', 'Windows-1256');
        }
        $alias = ['windows-1256' => 'Windows-1256', 'cp1256' => 'Windows-1256', 'iso-8859-6' => 'ISO-8859-6', 'ks_c_5601-1987' => 'CP949', 'gb2312' => 'GB18030', 'x-mac-arabic' => 'Windows-1256'];
        $cs2 = $alias[$cs] ?? $charset;
        $r = @iconv($cs2, 'UTF-8//IGNORE', $s);
        if ($r === false) { try { $r = mb_convert_encoding($s, 'UTF-8', $cs2); } catch (Throwable) { $r = mb_convert_encoding($s, 'UTF-8', 'UTF-8'); } }
        return $r;
    }

    public static function decodeHeader(string $s): string {
        if ($s === '') return '';
        if (!str_contains($s, '=?')) return self::toUtf8($s, 'utf-8');
        // join adjacent encoded words (whitespace between them is not significant)
        $s = preg_replace('/(=\?[^?]+\?[bBqQ]\?[^?]*\?=)\s+(?==\?)/', '$1', $s);
        return (string)preg_replace_callback('/=\?([^?]+)\?([bBqQ])\?([^?]*)\?=/', function ($m) {
            $cs = preg_replace('/\*.*$/', '', $m[1]);
            $data = strtoupper($m[2]) === 'B' ? base64_decode($m[3]) : quoted_printable_decode(str_replace('_', ' ', $m[3]));
            return self::toUtf8((string)$data, $cs);
        }, $s);
    }

    /** "Name" <a@b>, c@d → [['name'=>..,'email'=>..], ...] */
    public static function addressList(string $raw): array {
        $raw = trim($raw);
        if ($raw === '') return [];
        $out = []; $cur = ''; $q = false; $depth = 0;
        for ($i = 0, $n = strlen($raw); $i < $n; $i++) {
            $c = $raw[$i];
            if ($c === '"' && ($i === 0 || $raw[$i - 1] !== '\\')) $q = !$q;
            if (!$q && $c === '<') $depth++;
            if (!$q && $c === '>') $depth--;
            if (!$q && $depth <= 0 && ($c === ',' || $c === ';')) { $out[] = $cur; $cur = ''; continue; }
            $cur .= $c;
        }
        $out[] = $cur;
        $res = [];
        foreach ($out as $a) {
            $a = trim($a);
            if ($a === '') continue;
            if (preg_match('/^(.*)<([^>]*)>\s*$/s', $a, $m)) {
                $name = trim(trim($m[1]), '"');
                $res[] = ['name' => self::decodeHeader(stripslashes($name)), 'email' => trim($m[2])];
            } else {
                $res[] = ['name' => '', 'email' => trim($a, '<> ')];
            }
        }
        return $res;
    }
    public static function formatAddressPlain(array $a): string {
        $n = str_replace(['"', '<', '>', ','], '', $a['name']);
        return $n !== '' ? '"' . $n . '" <' . $a['email'] . '>' : $a['email'];
    }
    public static function addrText(array $list, bool $withEmail = true): string {
        return implode('، ', array_map(fn($a) => $a['name'] !== '' ? ($withEmail ? $a['name'] . ' <' . $a['email'] . '>' : $a['name']) : $a['email'], $list));
    }

    /** Content-Type / Content-Disposition value + params (RFC 2231 aware) */
    public static function parseParams(string $v): array {
        $parts = []; $cur = ''; $q = false;
        for ($i = 0, $n = strlen($v); $i < $n; $i++) {
            $c = $v[$i];
            if ($c === '"') $q = !$q;
            if ($c === ';' && !$q) { $parts[] = $cur; $cur = ''; continue; }
            $cur .= $c;
        }
        $parts[] = $cur;
        $value = strtolower(trim(array_shift($parts)));
        $params = []; $cont = [];
        foreach ($parts as $p) {
            $eq = strpos($p, '='); if ($eq === false) continue;
            $k = strtolower(trim(substr($p, 0, $eq))); $val = trim(substr($p, $eq + 1));
            if (strlen($val) >= 2 && $val[0] === '"' && str_ends_with($val, '"')) $val = stripcslashes(substr($val, 1, -1));
            if (preg_match('/^([^*]+)\*(\d+)?(\*)?$/', $k, $m)) {   // RFC 2231
                $cont[$m[1]][(int)($m[2] ?? 0)] = [$val, isset($m[3]) || (!isset($m[2]) && str_ends_with($k, '*'))];
            } else $params[$k] = $val;
        }
        foreach ($cont as $k => $segs) {
            ksort($segs); $s = ''; $charset = 'utf-8';
            foreach ($segs as $idx => [$val, $enc]) {
                if ($enc) {
                    if ($idx === 0 && preg_match("/^([^']*)'[^']*'(.*)$/s", $val, $m)) { $charset = $m[1] ?: 'utf-8'; $val = $m[2]; }
                    $val = rawurldecode($val);
                }
                $s .= $val;
            }
            $params[$k] = self::toUtf8($s, $charset);
        }
        foreach ($params as $k => $v2) if (str_contains($v2, '=?')) $params[$k] = self::decodeHeader($v2);
        return [$value, $params];
    }

    // ---------------- body tree ----------------
    /**
     * Parse a full RFC 822 message into a flat list of leaf parts with ids "1", "1.2", ...
     * @return array{headers: array, parts: array}
     */
    public static function parse(string $raw): array {
        [$hdr, $body] = self::split($raw);
        $headers = self::parseHeaders($hdr);
        $parts = [];
        self::walk($headers, $body, '1', $parts, 0);
        return ['headers' => $headers, 'parts' => $parts];
    }
    private static function split(string $raw): array {
        $p = strpos($raw, "\r\n\r\n"); $l = 4;
        $p2 = strpos($raw, "\n\n");
        if ($p === false || ($p2 !== false && $p2 < $p)) { $p = $p2; $l = 2; }
        if ($p === false) return [$raw, ''];
        return [substr($raw, 0, $p), substr($raw, $p + $l)];
    }
    private static function walk(array $headers, string $body, string $id, array &$parts, int $depth): void {
        [$ct, $params] = self::parseParams(self::headerValue($headers, 'content-type') ?: 'text/plain; charset=us-ascii');
        if ($depth > 20) return;
        if (str_starts_with($ct, 'multipart/') && !empty($params['boundary'])) {
            $b = '--' . $params['boundary'];
            $end = strpos($body, $b . '--');
            if ($end !== false) $body = substr($body, 0, $end);   // drop epilogue
            $chunks = preg_split('/(?:^|\r?\n)' . preg_quote($b, '/') . '[ \t]*\r?\n/', $body);
            array_shift($chunks); // preamble
            $n = 0;
            foreach ($chunks as $chunk) {
                if (trim($chunk) === '' ) continue;
                $n++;
                [$h, $bd] = self::split($chunk);
                $hh = self::parseHeaders($h);
                if (!$hh && !preg_match('/^[\w-]+:/', $chunk)) { $hh = []; $bd = $chunk; }
                self::walk($hh, $bd, $id . '.' . $n, $parts, $depth + 1);
            }
            return;
        }
        [$disp, $dparams] = self::parseParams(self::headerValue($headers, 'content-disposition'));
        $enc = strtolower(trim(self::headerValue($headers, 'content-transfer-encoding')));
        $name = $dparams['filename'] ?? ($params['name'] ?? '');
        $cid = trim(self::headerValue($headers, 'content-id'), '<> ');
        $parts[] = [
            'id' => $id, 'type' => $ct ?: 'text/plain', 'charset' => $params['charset'] ?? '',
            'enc' => $enc, 'disposition' => $disp, 'name' => $name, 'cid' => $cid, 'body' => $body,
            'is_attachment' => $disp === 'attachment' || ($name !== '' && !in_array($ct, ['text/plain', 'text/html'], true) && $cid === '')
                || ($name !== '' && $disp !== 'inline' && in_array($ct, ['text/plain', 'text/html'], true)) || $ct === 'message/rfc822',
        ];
    }
    public static function decodeBody(array $part): string {
        $b = $part['body'];
        $b = match ($part['enc']) {
            'base64' => (string)base64_decode(preg_replace('/[^A-Za-z0-9+\/=]/', '', $b)),
            'quoted-printable' => quoted_printable_decode($b),
            default => $b,
        };
        return $b;
    }
    public static function partText(array $part): string { return self::toUtf8(self::decodeBody($part), $part['charset']); }

    /** Choose bodies: ['html'=>?string, 'text'=>?string, 'attachments'=>[], 'inline'=>[cid=>part]] */
    public static function bodies(array $parsed): array {
        $html = null; $text = null; $att = []; $inline = [];
        foreach ($parsed['parts'] as $p) {
            if ($p['is_attachment']) { $att[] = $p; continue; }
            if ($p['type'] === 'text/html' && $html === null) { $html = self::partText($p); continue; }
            if ($p['type'] === 'text/plain' && $text === null) { $text = self::partText($p); continue; }
            if (str_starts_with($p['type'], 'image/')) { if ($p['cid'] !== '') $inline[$p['cid']] = $p; else $att[] = $p; continue; }
            if (!in_array($p['type'], ['text/plain', 'text/html'], true)) $att[] = $p;
        }
        return ['html' => $html, 'text' => $text, 'attachments' => $att, 'inline' => $inline];
    }

    // ---------------- build ----------------
    public static function encodeHeader(string $s): string {
        if (!preg_match('/[^\x20-\x7e]/', $s)) return $s;
        return mb_encode_mimeheader($s, 'UTF-8', 'B', "\r\n", 9);
    }
    public static function formatAddress(string $email, string $name = ''): string {
        $name = trim(str_replace(["\r", "\n", '"'], '', $name));
        if ($name === '') return $email;
        $enc = preg_match('/[^\x20-\x7e]/', $name) ? mb_encode_mimeheader($name, 'UTF-8', 'B', "\r\n") : '"' . $name . '"';
        return $enc . ' <' . $email . '>';
    }
    private static function b64(string $s): string { return rtrim(chunk_split(base64_encode($s), 76, "\r\n")); }
    private static function qp(string $s): string { return quoted_printable_encode(str_replace(["\r\n", "\r"], ["\n", "\n"], $s)); }
    private static function filenameParam(string $name): string {
        $name = str_replace(["\r", "\n", '"', '\\'], '', $name);
        if (!preg_match('/[^\x20-\x7e]/', $name)) return 'filename="' . $name . '"';
        return "filename*=UTF-8''" . rawurlencode($name);
    }

    /**
     * @param array $m keys: from_email, from_name, to[], cc[], bcc[], subject, text, html, in_reply_to, references,
     *                 attachments: [['name','type','data']], include_bcc(bool)
     */
    public static function build(array $m): array {
        $domain = substr(strrchr($m['from_email'], '@') ?: '@localhost', 1);
        $msgid = '<' . bin2hex(random_bytes(12)) . '.' . time() . '@' . $domain . '>';
        $h = [];
        $h[] = 'Date: ' . date('r');
        $h[] = 'From: ' . self::formatAddress($m['from_email'], $m['from_name'] ?? '');
        if ($m['to']) $h[] = 'To: ' . implode(",\r\n ", $m['to']);
        if ($m['cc']) $h[] = 'Cc: ' . implode(",\r\n ", $m['cc']);
        $bccLine = $m['bcc'] ? 'Bcc: ' . implode(",\r\n ", $m['bcc']) : null;
        $h[] = 'Subject: ' . self::encodeHeader($m['subject']);
        $h[] = 'Message-ID: ' . $msgid;
        if (!empty($m['in_reply_to'])) $h[] = 'In-Reply-To: ' . $m['in_reply_to'];
        if (!empty($m['references'])) $h[] = 'References: ' . $m['references'];
        $h[] = 'MIME-Version: 1.0';
        $h[] = 'X-Mailer: ' . (cfg('brand.mailer', 'OnWebs Webmail'));

        $alt = '=_alt_' . bin2hex(random_bytes(8));
        $altBody = "Content-Type: multipart/alternative; boundary=\"$alt\"\r\n\r\n"
            . "--$alt\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: quoted-printable\r\n\r\n" . self::qp($m['text']) . "\r\n"
            . "--$alt\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: quoted-printable\r\n\r\n" . self::qp($m['html']) . "\r\n"
            . "--$alt--\r\n";
        if (!empty($m['attachments'])) {
            $mix = '=_mix_' . bin2hex(random_bytes(8));
            $body = "Content-Type: multipart/mixed; boundary=\"$mix\"\r\n\r\nThis is a multi-part message in MIME format.\r\n--$mix\r\n" . $altBody;
            foreach ($m['attachments'] as $a) {
                $type = preg_match('#^[a-z0-9.+-]+/[a-z0-9.+-]+$#i', $a['type']) ? $a['type'] : 'application/octet-stream';
                $body .= "--$mix\r\nContent-Type: $type\r\nContent-Transfer-Encoding: base64\r\nContent-Disposition: attachment; " . self::filenameParam($a['name']) . "\r\n\r\n"
                    . self::b64($a['data']) . "\r\n";
            }
            $body .= "--$mix--\r\n";
        } else $body = $altBody;
        // $body starts with its own Content-Type header line(s)
        $head = implode("\r\n", $h);
        return [
            'message_id' => $msgid,
            'send' => $head . "\r\n" . $body,
            'store' => $head . ($bccLine ? "\r\n" . $bccLine : '') . "\r\n" . $body,
        ];
    }

    public static function textToHtml(string $text): string {
        $e = htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $e = preg_replace('~(https?://[^\s<>"\']+)~i', '<a href="$1">$1</a>', $e);
        return '<!DOCTYPE html><html><head><meta charset="utf-8"></head><body><div dir="auto" style="font-family:Tahoma,Vazirmatn,Arial,sans-serif;font-size:14px;line-height:1.8;white-space:pre-wrap">'
            . $e . '</div></body></html>';
    }
    public static function htmlToText(string $html): string {
        $html = preg_replace('#<(script|style|head)[^>]*>.*?</\1>#si', '', $html);
        $html = preg_replace('#<br\s*/?>#i', "\n", (string)$html);
        $html = preg_replace('#</(p|div|tr|h[1-6]|li|blockquote)>#i', "\n", (string)$html);
        $t = html_entity_decode(strip_tags((string)$html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $t = preg_replace("/[ \t]+\n/", "\n", $t);
        return trim((string)preg_replace("/\n{3,}/", "\n\n", (string)$t));
    }
}
