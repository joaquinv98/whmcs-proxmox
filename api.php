<?php
if (!defined('WHMCS')) { http_response_code(404); exit; }

/** One transport policy for every PVE request. Never log bodies or credentials. */
function proxmox_custom_apiRequest($hostname, $tokenId, $secret, $method, $path, array $fields = [], $timeout = 30)
{
    $base = proxmox_custom_httpsOrigin($hostname);
    if (!preg_match('~^/[a-zA-Z0-9_/%!@.:-]+$~D', $path) || strpos($path, '..') !== false || strpos($path, '//') !== false) {
        throw new InvalidArgumentException('Invalid Proxmox API path.');
    }
    foreach (explode('/', $path) as $segment) {
        $decoded = rawurldecode($segment);
        if (in_array($decoded, ['.', '..'], true) || preg_match('~[/\\\\%\x00-\x20\x7f]~', $decoded)) {
            throw new InvalidArgumentException('Invalid encoded Proxmox API path.');
        }
    }
    if (!in_array($method, ['GET', 'POST', 'PUT', 'DELETE'], true)
        || preg_match('/[\r\n]/', $tokenId . $secret) || $tokenId === '' || $secret === '') {
        throw new InvalidArgumentException('Invalid Proxmox request configuration.');
    }
    $url = $base . '/api2/json' . $path;
    $encoded = http_build_query($fields, '', '&', PHP_QUERY_RFC3986);
    if ($method === 'GET' && $encoded !== '') { $url .= '?' . $encoded; }
    $options = [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_CONNECTTIMEOUT => min(10, max(1, (int) $timeout)),
        CURLOPT_TIMEOUT => max(1, min(300, (int) $timeout)),
        CURLOPT_HTTPHEADER => ['Authorization: PVEAPIToken=' . $tokenId . '=' . $secret,
            'Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'],
    ];
    if ($method !== 'GET') { $options[CURLOPT_POSTFIELDS] = $encoded; }
    $caFile = getenv('PROXMOX_CA_FILE');
    if ($caFile) { $options[CURLOPT_CAINFO] = $caFile; }
    $ch = curl_init($url);
    curl_setopt_array($ch, $options);
    try {
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_errno($ch);
    } finally {
        curl_close($ch);
    }
    if ($body === false) { throw new RuntimeException('Proxmox transport failed (cURL ' . $error . ').'); }
    if ($status < 200 || $status >= 300) {
        throw new RuntimeException('Proxmox ' . $method . ' ' . $path . ' failed (HTTP ' . $status . ').', $status);
    }
    try { $response = json_decode($body, true, 512, JSON_THROW_ON_ERROR); }
    catch (JsonException $e) { throw new RuntimeException('Proxmox returned invalid JSON.'); }
    if (!is_array($response) || !array_key_exists('data', $response) || !empty($response['errors'])) {
        throw new RuntimeException('Proxmox returned an invalid API response.');
    }
    return $response['data'];
}

function proxmox_custom_httpsOrigin($hostname)
{
    $url = strpos((string) $hostname, '://') === false ? 'https://' . $hostname : (string) $hostname;
    $parts = parse_url($url);
    if (!$parts || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])
        || isset($parts['user'], $parts['pass']) || isset($parts['user']) || isset($parts['pass'])
        || isset($parts['query']) || isset($parts['fragment'])
        || !in_array($parts['path'] ?? '', ['', '/'], true)
        || preg_match('/[\x00-\x20\x7f\\\\]/', $url)) {
        throw new InvalidArgumentException('An HTTPS origin without credentials or path is required.');
    }
    return rtrim($url, '/');
}

function proxmox_custom_vmPath($node, $vmid)
{
    if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]*$/D', (string) $node)
        || !ctype_digit((string) $vmid) || (int) $vmid < 100 || (int) $vmid > 999999999) {
        throw new InvalidArgumentException('Invalid Proxmox node or VMID.');
    }
    return '/nodes/' . $node . '/qemu/' . (int) $vmid;
}
