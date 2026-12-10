<?php
/* Minimal SMTP submission client (localhost:587, STARTTLS, AUTH PLAIN as the mailbox user). */
declare(strict_types=1);

final class SmtpError extends RuntimeException {}

final class Smtp {
    private $s;
    public function __construct(private string $host, private int $port) {}

    private function read(): array {
        $lines = []; $code = 0;
        while (($l = fgets($this->s, 4096)) !== false) {
            $lines[] = rtrim($l); $code = (int)substr($l, 0, 3);
            if (strlen($l) < 4 || $l[3] !== '-') break;
        }
        if (!$lines) throw new SmtpError('connection closed');
        return [$code, implode("\n", $lines)];
    }
    private function cmd(string $c, array $ok): array {
        fwrite($this->s, $c . "\r\n");
        [$code, $msg] = $this->read();
        if (!in_array($code, $ok, true)) throw new SmtpError($msg);
        return [$code, $msg];
    }

    public function send(string $user, string $pass, string $from, array $rcpts, string $data): void {
        $this->s = @stream_socket_client("tcp://{$this->host}:{$this->port}", $en, $es, 15);
        if (!$this->s) throw new SmtpError('connect failed');
        stream_set_timeout($this->s, 120);
        try {
            [$c] = $this->read(); if ($c !== 220) throw new SmtpError('bad greeting');
            $this->cmd('EHLO webmail.local', [250]);
            $this->cmd('STARTTLS', [220]);
            stream_context_set_option($this->s, 'ssl', 'verify_peer', false);
            stream_context_set_option($this->s, 'ssl', 'verify_peer_name', false);
            if (!stream_socket_enable_crypto($this->s, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT)) throw new SmtpError('tls failed');
            $this->cmd('EHLO webmail.local', [250]);
            $this->cmd('AUTH PLAIN ' . base64_encode("\0$user\0$pass"), [235]);
            $data = preg_replace("/(?<!\r)\n/", "\r\n", $data);
            $this->cmd("MAIL FROM:<$from> SIZE=" . strlen((string)$data), [250]);   // lets quota-status refuse a too-big message at RCPT
            foreach ($rcpts as $r) $this->cmd("RCPT TO:<$r>", [250, 251]);
            $this->cmd('DATA', [354]);
            $data = preg_replace('/^\./m', '..', (string)$data);
            $data = rtrim((string)$data, "\r\n") . "\r\n.\r\n";
            for ($off = 0, $len = strlen($data); $off < $len; $off += $w) {
                $w = fwrite($this->s, substr($data, $off, 65536));
                if (!$w) throw new SmtpError('write failed');
            }
            [$c, $m] = $this->read(); if ($c !== 250) throw new SmtpError($m);
            $this->cmd('QUIT', [221]);
        } finally { @fclose($this->s); }
    }
}
