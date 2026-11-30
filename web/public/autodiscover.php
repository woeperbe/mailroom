<?php
// Autodiscover for Exchange ActiveSync clients (mobilesync schema) and
// Outlook-style IMAP/SMTP settings (outlook schema).
declare(strict_types=1);
require __DIR__ . '/../app/lib.php';

$host = cfg('hostname');
$body = (string)file_get_contents('php://input');
$email = '';
$schema = 'http://schemas.microsoft.com/exchange/autodiscover/outlook/responseschema/2006a';

if ($body !== '') {
    $prev = libxml_use_internal_errors(true);
    $xml = simplexml_load_string($body, 'SimpleXMLElement', LIBXML_NONET);
    libxml_use_internal_errors($prev);
    if ($xml !== false) {
        $req = $xml->children()->Request ?? $xml->Request ?? null;
        foreach ($xml->xpath('//*[local-name()="EMailAddress"]') ?: [] as $n) { $email = trim((string)$n); }
        foreach ($xml->xpath('//*[local-name()="AcceptableResponseSchema"]') ?: [] as $n) { $schema = trim((string)$n); }
    }
}
$email = filter_var($email, FILTER_VALIDATE_EMAIL) ? strtolower($email) : '';
$name = $email;
if ($email !== '') {
    try {
        $n = q('SELECT name FROM mailbox WHERE username=? AND active=1', [$email])->fetchColumn();
        if ($n) $name = $n;
    } catch (Throwable $e) {
        // database unavailable: still answer with server settings
    }
}

header('Content-Type: application/xml; charset=utf-8');
$e = fn($s) => htmlspecialchars((string)$s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
echo '<?xml version="1.0" encoding="utf-8"?>' . "\n";

if (stripos($schema, 'mobilesync') !== false) {
    $url = "https://$host/Microsoft-Server-ActiveSync";
    echo <<<XML
<Autodiscover xmlns="http://schemas.microsoft.com/exchange/autodiscover/responseschema/2006">
  <Response xmlns="http://schemas.microsoft.com/exchange/autodiscover/mobilesync/responseschema/2006">
    <Culture>en:en</Culture>
    <User>
      <DisplayName>{$e($name)}</DisplayName>
      <EMailAddress>{$e($email)}</EMailAddress>
    </User>
    <Action>
      <Settings>
        <Server>
          <Type>MobileSync</Type>
          <Url>{$e($url)}</Url>
          <Name>{$e($url)}</Name>
        </Server>
      </Settings>
    </Action>
  </Response>
</Autodiscover>
XML;
    exit;
}

echo <<<XML
<Autodiscover xmlns="http://schemas.microsoft.com/exchange/autodiscover/responseschema/2006">
  <Response xmlns="http://schemas.microsoft.com/exchange/autodiscover/outlook/responseschema/2006a">
    <User>
      <DisplayName>{$e($name)}</DisplayName>
    </User>
    <Account>
      <AccountType>email</AccountType>
      <Action>settings</Action>
      <Protocol>
        <Type>IMAP</Type>
        <Server>{$e($host)}</Server>
        <Port>993</Port>
        <DomainRequired>off</DomainRequired>
        <LoginName>{$e($email)}</LoginName>
        <SPA>off</SPA>
        <SSL>on</SSL>
        <AuthRequired>on</AuthRequired>
      </Protocol>
      <Protocol>
        <Type>SMTP</Type>
        <Server>{$e($host)}</Server>
        <Port>465</Port>
        <DomainRequired>off</DomainRequired>
        <LoginName>{$e($email)}</LoginName>
        <SPA>off</SPA>
        <Encryption>SSL</Encryption>
        <AuthRequired>on</AuthRequired>
        <UsePOPAuth>off</UsePOPAuth>
        <SMTPLast>off</SMTPLast>
      </Protocol>
    </Account>
  </Response>
</Autodiscover>
XML;
