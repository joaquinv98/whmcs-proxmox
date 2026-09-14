<?php
if (!defined('WHMCS')) { http_response_code(404); exit; }

/** Invoked only by WHMCS custom actions; lifecycle/API automation uses lower-level helpers. */
function proxmox_custom_requireClientAction(array $params, $console = false)
{
    $current = new \WHMCS\Authentication\CurrentUser();
    $admin = defined('ADMINAREA') && ADMINAREA && $current->admin();
    $hosting = \WHMCS\Database\Capsule::table('tblhosting')->where('id', (int) $params['serviceid'])->first();
    if (!$hosting || (int) $hosting->userid !== (int) $params['userid']
        || (int) $hosting->server !== (int) $params['serverid']) {
        throw new RuntimeException('Service ownership or server assignment changed. Reload the service.');
    }
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { throw new RuntimeException('This action requires POST.'); }
    if ($admin) {
        if (!function_exists('check_token')) { throw new RuntimeException('WHMCS request validation is unavailable.'); }
        check_token('WHMCS.admin.default');
    }
    if (!$admin) {
        $user = $current->user();
        $client = $current->client();
        if (!$user || !$client || (int) $client->id !== (int) $hosting->userid) {
            throw new RuntimeException('Access to this service is not authorized.');
        }
        $membership = \WHMCS\Database\Capsule::table('tblusers_clients')
            ->where('auth_user_id', (int) $user->id)->where('client_id', (int) $client->id)->first();
        $permissions = $membership ? array_map('trim', explode(',', (string) $membership->permissions)) : [];
        if (!$membership || (!(int) $membership->owner && (!in_array('manageproducts', $permissions, true)
                || ($console && !in_array('productsso', $permissions, true))))) {
            throw new RuntimeException('Your account does not have permission to manage this service.');
        }
        $expected = $_SESSION['proxmox_custom_csrf'] ?? '';
        $received = $_POST['proxmox_token'] ?? '';
        if (!is_string($expected) || strlen($expected) !== 64 || !is_string($received) || !hash_equals($expected, $received)) {
            throw new RuntimeException('Invalid request token. Reload the service and try again.');
        }
    }
    if ($hosting->domainstatus !== 'Active') { throw new RuntimeException('This service is not active.'); }
    if ($console && proxmox_custom_GetOption($params, 'EnableConsole', '') !== 'on') {
        throw new RuntimeException('Console access is disabled for this product.');
    }
}

function proxmox_custom_consoleGrant(array $params, $node, $vmid, $revoke = false)
{
    $secret = getenv('CONSOLE_SHARED_SECRET');
    if (!is_string($secret) || strlen($secret) < 32) { throw new RuntimeException('Console gateway secret is not configured.'); }
    $now = time();
    $payload = ['v' => 1, 'aud' => $revoke ? 'whmcs-proxmox-console-revoke' : 'whmcs-proxmox-console',
        'server' => (string) $params['serverid'], 'sub' => (int) $params['serviceid'],
        'iat' => $now, 'exp' => $now + 60, 'jti' => bin2hex(random_bytes(24))];
    if (!$revoke) {
        proxmox_custom_vmPath($node, $vmid);
        $payload['node'] = $node;
        $payload['vmid'] = (int) $vmid;
    }
    $encoded = rtrim(strtr(base64_encode(json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
    return $encoded . '.' . rtrim(strtr(base64_encode(hash_hmac('sha256', $encoded, $secret, true)), '+/', '-_'), '=');
}

/** Legacy mappings are administrator-managed; new VMs also carry a durable ownership marker. */
function proxmox_custom_assertVmOwnership(array $params)
{
    proxmox_custom_ensureProvisioningTable();
    $record = \WHMCS\Database\Capsule::table('mod_proxmox_provisioning')->where('service_id', (int) $params['serviceid'])->first();
    if (!$record) { return; }
    if ((int) $record->server_id !== (int) $params['serverid']) {
        throw new RuntimeException('Provisioning server assignment changed. Administrator review required.');
    }
    $node = proxmox_custom_resolveVMNode($params['serverhostname'], $params['serverusername'], $params['serverpassword'], $record->vmid);
    $config = proxmox_custom_getVMConfig($params['serverhostname'], $params['serverusername'], $params['serverpassword'], $node, $record->vmid);
    $expected = $record->stage === 'reinstall-pending' ? $record->previous_description : $record->marker;
    if (!is_string($expected) || ($config['description'] ?? '') !== $expected) {
        throw new RuntimeException('VM ownership marker mismatch. Administrator review required.');
    }
}

/** Validate metadata before any clone or reinstall deletion; missing fields can be created later. */
function proxmox_custom_validateServiceFields($serviceId)
{
    foreach (['VMID', 'IP', 'Last Reinstall Time'] as $name) {
        $field = proxmox_custom_serviceField($serviceId, $name);
        if ($field && !(int) $field->adminonly) {
            throw new RuntimeException($name . ' must be an administrator-only custom field. Complete the migration first.');
        }
    }
}

function proxmox_custom_revokeConsoleSessions(array $params)
{
    $origin = getenv('CONSOLE_PUBLIC_ORIGIN');
    // Gateway has not been configured on installations without the console feature.
    if (!$origin) { return; }
    $url = proxmox_custom_httpsOrigin($origin) . '/api/revoke';
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 10,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_POSTFIELDS => json_encode(['grant' => proxmox_custom_consoleGrant($params, '', 0, true)], JSON_THROW_ON_ERROR)]);
    try { $body = curl_exec($ch); $status = curl_getinfo($ch, CURLINFO_HTTP_CODE); }
    finally { curl_close($ch); }
    if ($body === false || $status < 200 || $status >= 300) {
        throw new RuntimeException('Could not revoke existing console sessions.');
    }
}
