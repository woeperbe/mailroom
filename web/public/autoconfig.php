<?php
// Thunderbird / K-9 / FairEmail autoconfig (config-v1.1.xml)
declare(strict_types=1);
require __DIR__ . '/../app/lib.php';

$host = cfg('hostname');
$email = strtolower(trim((string)($_GET['emailaddress'] ?? '')));
$domain = filter_var($email, FILTER_VALIDATE_EMAIL) ? substr($email, strrpos($email, '@') + 1) : '';
if ($domain === '') {
    $h = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
    $domain = preg_replace('/^(autoconfig|autodiscover)\./', '', preg_replace('/:\d+$/', '', $h));
}
if (!valid_domain($domain)) {
    $domain = (string)cfg('primary_domain');
}
$e = fn($s) => htmlspecialchars((string)$s, ENT_XML1 | ENT_QUOTES, 'UTF-8');

header('Content-Type: application/xml; charset=utf-8');
echo <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<clientConfig version="1.1">
  <emailProvider id="{$e($domain)}">
    <domain>{$e($domain)}</domain>
    <displayName>{$e($domain)} mail</displayName>
    <displayShortName>{$e($domain)}</displayShortName>
    <incomingServer type="imap">
      <hostname>{$e($host)}</hostname>
      <port>993</port>
      <socketType>SSL</socketType>
      <authentication>password-cleartext</authentication>
      <username>%EMAILADDRESS%</username>
    </incomingServer>
    <outgoingServer type="smtp">
      <hostname>{$e($host)}</hostname>
      <port>465</port>
      <socketType>SSL</socketType>
      <authentication>password-cleartext</authentication>
      <username>%EMAILADDRESS%</username>
    </outgoingServer>
  </emailProvider>
  <addressBook type="carddav">
    <username>%EMAILADDRESS%</username>
    <authentication system="http">password-cleartext</authentication>
    <serverURL>https://{$e($host)}/SOGo/dav/</serverURL>
  </addressBook>
  <calendar type="caldav">
    <username>%EMAILADDRESS%</username>
    <authentication system="http">password-cleartext</authentication>
    <serverURL>https://{$e($host)}/SOGo/dav/</serverURL>
  </calendar>
</clientConfig>
XML;
