<?php
/* Mail client auto-setup: Thunderbird autoconfig (GET /mail/config-v1.1.xml) and
 * Outlook autodiscover (POST /autodiscover/autodiscover.xml). No DB, no secrets. */
declare(strict_types=1);
$cfg = require dirname(__DIR__) . '/config/config.php';
$host = (string)($cfg['mail_host'] ?? 'localhost');
$brand = (string)($cfg['brand']['company'] ?? 'OnWebs');
$x = fn(string $s) => htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
header('Content-Type: application/xml; charset=utf-8');
header('X-Content-Type-Options: nosniff');
$path = (string)parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);

if (stripos($path, '/autodiscover/autodiscover.xml') === 0) {
    $body = file_get_contents('php://input', false, null, 0, 8192) ?: '';
    $email = preg_match('#<EMailAddress>\s*([^<\s]{3,254})\s*</EMailAddress>#i', $body, $m) && filter_var($m[1], FILTER_VALIDATE_EMAIL) ? strtolower($m[1]) : '';
    $proto = fn(string $t, int $port, string $enc) => "<Protocol><Type>$t</Type><Server>{$x($host)}</Server><Port>$port</Port><LoginName>{$x($email)}</LoginName><DomainRequired>off</DomainRequired><SPA>off</SPA>"
        . ($enc === 'tls' ? '<Encryption>TLS</Encryption>' : '<SSL>on</SSL>') . "<AuthRequired>on</AuthRequired></Protocol>";
    echo '<?xml version="1.0" encoding="utf-8"?>' . "\n"
        . '<Autodiscover xmlns="http://schemas.microsoft.com/exchange/autodiscover/responseschema/2006"><Response xmlns="http://schemas.microsoft.com/exchange/autodiscover/outlook/responseschema/2006a"><Account><AccountType>email</AccountType><Action>settings</Action>'
        . $proto('IMAP', 993, 'ssl') . $proto('SMTP', 465, 'ssl') . '</Account></Response></Autodiscover>';
    exit;
}
if (stripos($path, '/mail/config-v1.1.xml') !== 0 && stripos($path, '/.well-known/autoconfig/mail/config-v1.1.xml') !== 0) { http_response_code(404); echo '<error/>'; exit; }
$email = strtolower((string)($_GET['emailaddress'] ?? ''));
$domain = filter_var($email, FILTER_VALIDATE_EMAIL) ? substr($email, strpos($email, '@') + 1) : preg_replace('/^(autoconfig|autodiscover)\./', '', strtolower((string)($_SERVER['HTTP_HOST'] ?? '')));
$domain = preg_match('/^[a-z0-9.-]{3,253}$/', (string)$domain) ? $domain : 'localhost';
$srv = fn(string $tag, string $type, int $port, string $sock) => "  <$tag type=\"$type\"><hostname>{$x($host)}</hostname><port>$port</port><socketType>$sock</socketType><username>%EMAILADDRESS%</username><authentication>password-cleartext</authentication></$tag>\n";
echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n<clientConfig version=\"1.1\">\n <emailProvider id=\"{$x($domain)}\">\n  <domain>{$x($domain)}</domain>\n  <displayName>{$x($brand)}</displayName>\n  <displayShortName>{$x($brand)}</displayShortName>\n"
    . $srv('incomingServer', 'imap', 993, 'SSL') . $srv('incomingServer', 'pop3', 995, 'SSL')
    . $srv('outgoingServer', 'smtp', 465, 'SSL') . $srv('outgoingServer', 'smtp', 587, 'STARTTLS')
    . " </emailProvider>\n</clientConfig>\n";
