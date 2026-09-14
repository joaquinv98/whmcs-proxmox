<?php
// Run php -n tests/transport_test.php. No live requests: all cURL I/O is mocked.
if (extension_loaded('curl')) { throw new RuntimeException('Run this offline test with php -n (cURL disabled).'); }
define('WHMCS', true);
foreach (['CURLOPT_CUSTOMREQUEST','CURLOPT_RETURNTRANSFER','CURLOPT_FOLLOWLOCATION','CURLOPT_PROTOCOLS','CURLPROTO_HTTPS','CURLOPT_SSL_VERIFYPEER','CURLOPT_SSL_VERIFYHOST','CURLOPT_CONNECTTIMEOUT','CURLOPT_TIMEOUT','CURLOPT_HTTPHEADER','CURLOPT_POSTFIELDS','CURLOPT_CAINFO','CURLINFO_HTTP_CODE'] as $i => $name) { define($name, $i + 1); }
function curl_init($url) { $h = (object) ['url' => $url, 'options' => [], 'closed' => false]; $GLOBALS['handles'][] = $h; return $h; }
function curl_setopt_array($h, $options) { $h->options = $options; return true; }
function curl_exec($h) { $GLOBALS['executions']++; return $GLOBALS['body']; }
function curl_getinfo($h, $option) { return $GLOBALS['status']; }
function curl_errno($h) { return 60; }
function curl_close($h) { $h->closed = true; }
require __DIR__ . '/../api.php';
$checks = 0; $failures = [];
function check($ok, $name) { global $checks, $failures; $checks++; echo ($ok ? 'PASS ' : 'FAIL ') . $name . "\n"; if (!$ok) { $failures[] = $name; } }
function failure(callable $f, $name) { try { $f(); } catch (Throwable $e) { check(true, $name); return $e; } check(false, $name); return new RuntimeException('Expected rejection missing'); }
function state($body = '{"data":{"ok":true}}', $status = 200) { $GLOBALS['body'] = $body; $GLOBALS['status'] = $status; $GLOBALS['handles'] = []; $GLOBALS['executions'] = 0; }
function request($method = 'GET', $path = '/version', $fields = [], $timeout = 30) { return proxmox_custom_apiRequest('pve.example.test:8006', 'operator@pve!module', 'SECRET_TOKEN_VALUE', $method, $path, $fields, $timeout); }
state(); check(request() === ['ok' => true], 'returns API data without envelope'); $h = $GLOBALS['handles'][0];
check($h->url === 'https://pve.example.test:8006/api2/json/version', 'normalizes bare hostname to HTTPS origin');
check($h->options[CURLOPT_SSL_VERIFYPEER] === true && $h->options[CURLOPT_SSL_VERIFYHOST] === 2, 'certificate and hostname verification mandatory');
check($h->options[CURLOPT_FOLLOWLOCATION] === false && $h->options[CURLOPT_PROTOCOLS] === CURLPROTO_HTTPS, 'redirects disabled and protocols restricted to HTTPS');
check($h->options[CURLOPT_CONNECTTIMEOUT] === 10 && $h->options[CURLOPT_TIMEOUT] === 30, 'bounded transport timeouts');
check($h->closed && $GLOBALS['executions'] === 1, 'handle closes after one request with no implicit retry');
check(in_array('Authorization: PVEAPIToken=operator@pve!module=SECRET_TOKEN_VALUE', $h->options[CURLOPT_HTTPHEADER], true), 'token authentication uses header');
state(); request('GET', '/cluster/resources', ['type' => 'vm', 'text' => 'space / & +']); $h = $GLOBALS['handles'][0];
check(str_ends_with($h->url, '?type=vm&text=space%20%2F%20%26%20%2B') && !isset($h->options[CURLOPT_POSTFIELDS]), 'GET query uses RFC3986 encoding and no body');
foreach (['POST','PUT','DELETE'] as $method) { state('{"data":null}'); check(request($method, '/access/users', ['password' => 'a&b +']) === null, $method . ' permits valid null data'); $h = $GLOBALS['handles'][0]; check($h->options[CURLOPT_POSTFIELDS] === 'password=a%26b%20%2B', $method . ' form body encoded safely'); }
state(); request('GET', '/version', [], 9000); $h = $GLOBALS['handles'][0]; check($h->options[CURLOPT_TIMEOUT] === 300, 'maximum timeout capped');
state(); request('GET', '/version', [], -2); $h = $GLOBALS['handles'][0]; check($h->options[CURLOPT_TIMEOUT] === 1 && $h->options[CURLOPT_CONNECTTIMEOUT] === 1, 'nonpositive timeout gets safe minimum');
putenv('PROXMOX_CA_FILE=C:/test/private-ca.pem'); state(); request(); check($GLOBALS['handles'][0]->options[CURLOPT_CAINFO] === 'C:/test/private-ca.pem', 'custom CA path honored without disabling verification'); putenv('PROXMOX_CA_FILE');
foreach ([301,302,401,403,429,500,503] as $status) { state('{"data":null,"message":"SECRET_TOKEN_VALUE guest-password"}', $status); $e = failure(fn() => request(), 'HTTP ' . $status . ' rejected'); check($e->getCode() === $status && !str_contains($e->getMessage(), 'SECRET_TOKEN_VALUE') && !str_contains($e->getMessage(), 'guest-password'), 'HTTP error keeps status and redacts response secrets'); check($GLOBALS['handles'][0]->closed, 'HTTP rejection closes handle'); }
foreach (['<html>SECRET_TOKEN_VALUE</html>', '', 'null', '42', '[]', '{"message":"SECRET_TOKEN_VALUE"}', '{"data":null,"errors":{"password":"SECRET_TOKEN_VALUE"}}'] as $body) { state($body); $e = failure(fn() => request(), 'invalid JSON/envelope/error response rejected'); check(!str_contains($e->getMessage(), 'SECRET_TOKEN_VALUE'), 'malformed/error response not disclosed'); }
state(false); $e = failure(fn() => request(), 'transport failure rejected'); check($e->getMessage() === 'Proxmox transport failed (cURL 60).' && $GLOBALS['handles'][0]->closed, 'transport failure redacted and handle closed');
foreach (['http://pve.test','https://user:pass@pve.test','https://user@pve.test','https://pve.test/path','https://pve.test?x=1','https://pve.test#fragment',"https://pve.test\r\nX: y",'https://pve.test\\evil'] as $origin) { failure(fn() => proxmox_custom_httpsOrigin($origin), 'rejects unsafe origin ' . json_encode($origin)); }
check(proxmox_custom_httpsOrigin('https://[2001:db8::1]:8006/') === 'https://[2001:db8::1]:8006', 'HTTPS IPv6 origin remains valid');
foreach (['/nodes/../access/users','version','//evil.test/api','/version?token=secret',"/nodes/a\n/config"] as $path) { state(); failure(fn() => request('GET', $path), 'rejects malformed API path'); check($GLOBALS['executions'] === 0, 'invalid path rejected before transport'); }
foreach (['/nodes/%2e%2e/access/users','/nodes/%2Faccess/config','/nodes/%5caccess/config','/nodes/%252e%252e/config','/nodes/%00/config'] as $path) { state(); failure(fn() => request('GET', $path), 'rejects encoded traversal or path delimiter ' . $path); }
state(); request('GET', '/nodes/pve/tasks/UPID%3Apve%3A123%3A/status'); check($GLOBALS['executions'] === 1, 'encoded UPID colons remain valid');
failure(fn() => request('PATCH'), 'unsupported method rejected');
failure(fn() => proxmox_custom_apiRequest('pve.test', "id\r\nX-Header: injected", 'secret', 'GET', '/version'), 'token header injection rejected');
check(proxmox_custom_vmPath('pve-1', '101') === '/nodes/pve-1/qemu/101', 'VM route accepts valid node and VMID');
foreach ([['../node',101],['node/a',101],['node%2f',101],['node',99],['node','1e3'],['node','1000000000']] as [$node,$vmid]) { failure(fn() => proxmox_custom_vmPath($node,$vmid), 'invalid VM route rejected'); }
echo $checks . ' checks, ' . count($failures) . " failures\n";
exit($failures ? 1 : 0);
