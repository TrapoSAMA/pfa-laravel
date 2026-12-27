<?php

declare(strict_types=1);

// CLI example. Requires PHP cURL and a token with domains:read.
if (PHP_SAPI !== 'cli') {
    exit(1);
}

$base = rtrim((string) getenv('PFA_URL'), '/');
$token = (string) getenv('PFA_TOKEN');
$ca = getenv('PFA_CA');
if (! str_starts_with($base, 'https://') || ! filter_var($base, FILTER_VALIDATE_URL)
    || $token === '' || preg_match('/[\r\n]/', $token)) {
    fwrite(STDERR, "Set PFA_URL to your HTTPS installation and PFA_TOKEN to a bearer token.\n");
    exit(1);
}

$client = curl_init($base.'/api/v1/domains?limit=10&offset=0');
curl_setopt_array($client, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_FOLLOWLOCATION => false,
    CURLOPT_TIMEOUT => 15,
    CURLOPT_HTTPHEADER => ['Accept: application/json', 'Authorization: Bearer '.$token],
]);
if (is_string($ca) && $ca !== '') {
    curl_setopt($client, CURLOPT_CAINFO, $ca);
}
$body = curl_exec($client);
$status = curl_getinfo($client, CURLINFO_RESPONSE_CODE);
if (! is_string($body) || $status !== 200) {
    fwrite(STDERR, "Domain request failed (HTTP $status). Check TLS, permissions and rate limits.\n");
    exit(1);
}

$payload = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
if (! is_array($payload) || ! is_array($payload['data'] ?? null)) {
    throw new UnexpectedValueException('Expected a domain collection.');
}
foreach ($payload['data'] as $row) {
    if (! is_array($row) || ! is_string($row['domain'] ?? null)) {
        throw new UnexpectedValueException('Expected a domain name.');
    }
    echo $row['domain'], PHP_EOL;
}
