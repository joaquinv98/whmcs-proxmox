<?php
if (!defined('WHMCS')) { die('This file cannot be accessed directly'); }
use WHMCS\Database\Capsule;

// Use the same PDO connection for acquisition and release (MySQL advisory locks).
function proxmox_custom_withLock($key, callable $operation)
{
    $pdo = Capsule::connection()->getPdo();
    $name = 'proxmox:' . substr(hash('sha256', $key), 0, 48);
    $statement = $pdo->prepare('SELECT GET_LOCK(?, 10)');
    $statement->execute([$name]);
    if ((int) $statement->fetchColumn() !== 1) {
        throw new Exception('Another Proxmox operation is in progress. Retry shortly.');
    }
    try { return $operation(); }
    finally {
        $statement = $pdo->prepare('SELECT RELEASE_LOCK(?)');
        $statement->execute([$name]);
    }
}

function proxmox_custom_ensureProvisioningTable()
{
    if (!Capsule::schema()->hasTable('mod_proxmox_provisioning')) {
        throw new Exception('Provisioning schema is missing. An administrator must apply schema.sql before using this module.');
    }
}

function proxmox_custom_optionHasOverride(array $params, $name)
{
    foreach (['configoptions'] as $source) {
        foreach (($params[$source] ?? []) as $key => $value) {
            if (explode('|', $key, 2)[0] === $name) { return true; }
        }
    }
    return false;
}

function proxmox_custom_minimumMessage($resource, $minimum)
{
    // Use WHMCS's resolved client locale (including the language selector), not request input.
    $locale = class_exists('Lang') ? str_replace('-', '_', (string) \Lang::trans('locale')) : 'en';
    $messages = [
        'en' => ['cpu' => 'The operating system you selected requires at least %s CPU cores.', 'ramMB' => 'The operating system you selected requires at least %s %s of RAM.', 'diskGB' => 'The operating system you selected requires at least %s GB of storage.'],
        'es' => ['cpu' => 'El sistema operativo que elegiste requiere al menos %s núcleos.', 'ramMB' => 'El sistema operativo que elegiste requiere al menos %s %s de memoria RAM.', 'diskGB' => 'El sistema operativo que elegiste requiere al menos %s GB de almacenamiento.'],
        'pt' => ['cpu' => 'O sistema operativo selecionado requer pelo menos %s núcleos.', 'ramMB' => 'O sistema operativo selecionado requer pelo menos %s %s de memória RAM.', 'diskGB' => 'O sistema operativo selecionado requer pelo menos %s GB de armazenamento.'],
        'pt_BR' => ['cpu' => 'O sistema operacional que você escolheu requer pelo menos %s núcleos.', 'ramMB' => 'O sistema operacional que você escolheu requer pelo menos %s %s de memória RAM.', 'diskGB' => 'O sistema operacional que você escolheu requer pelo menos %s GB de armazenamento.'],
        'fr' => ['cpu' => 'Le système d’exploitation que vous avez choisi nécessite au moins %s cœurs de processeur.', 'ramMB' => 'Le système d’exploitation que vous avez choisi nécessite au moins %s %s de mémoire vive.', 'diskGB' => 'Le système d’exploitation que vous avez choisi nécessite au moins %s GB d’espace de stockage.'],
        'de' => ['cpu' => 'Das ausgewählte Betriebssystem benötigt mindestens %s CPU-Kerne.', 'ramMB' => 'Das ausgewählte Betriebssystem benötigt mindestens %s %s RAM.', 'diskGB' => 'Das ausgewählte Betriebssystem benötigt mindestens %s GB Speicherplatz.'],
        'it' => ['cpu' => 'Il sistema operativo che hai scelto richiede almeno %s core CPU.', 'ramMB' => 'Il sistema operativo che hai scelto richiede almeno %s %s di RAM.', 'diskGB' => 'Il sistema operativo che hai scelto richiede almeno %s GB di spazio di archiviazione.'],
        'cs' => ['cpu' => 'Pro vybraný operační systém je minimální počet jader CPU %s.', 'ramMB' => 'Vybraný operační systém vyžaduje alespoň %s %s paměti RAM.', 'diskGB' => 'Vybraný operační systém vyžaduje alespoň %s GB úložného prostoru.'],
        'hu' => ['cpu' => 'A kiválasztott operációs rendszer legalább %s CPU-magot igényel.', 'ramMB' => 'A kiválasztott operációs rendszer legalább %s %s RAM-ot igényel.', 'diskGB' => 'A kiválasztott operációs rendszer legalább %s GB tárhelyet igényel.'],
        'zh' => ['cpu' => '您選擇的作業系統至少需要 %s 個 CPU 核心。', 'ramMB' => '您選擇的作業系統至少需要 %s %s 記憶體。', 'diskGB' => '您選擇的作業系統至少需要 %s GB 儲存空間。'],
        'zh_CN' => ['cpu' => '您选择的操作系统至少需要 %s 个 CPU 核心。', 'ramMB' => '您选择的操作系统至少需要 %s %s 内存。', 'diskGB' => '您选择的操作系统至少需要 %s GB 存储空间。'],
    ];
    $translation = $messages[$locale] ?? $messages[explode('_', $locale, 2)[0]] ?? $messages['en'];
    $unit = 'MB';
    if ($resource === 'ramMB' && fmod((float) $minimum, 1024.0) === 0.0) { $minimum /= 1024; $unit = 'GB'; }
    return sprintf($translation[$resource], $minimum, $unit);
}

// Resource policy is applied only to a requested create/reinstall/order, never to running VMs.
function proxmox_custom_validateResources(array $params, array $template = null)
{
    $resources = [
        'cpu' => proxmox_custom_GetOption($params, 'CPUCores', 1),
        'ramMB' => proxmox_custom_GetOption($params, 'RAM', 2048),
        'diskGB' => proxmox_custom_GetOption($params, 'DiskSize', 20),
        'rate' => proxmox_custom_GetOption($params, 'NetworkSpeed', 20),
        'template' => proxmox_custom_GetOption($params, 'TemplateID', 100),
    ];
    foreach ($resources as $name => $value) {
        if (!is_numeric($value) || !is_finite((float) $value) || (float) $value <= 0) {
            throw new Exception("Invalid {$name}: a positive numeric value is required.");
        }
        $resources[$name] = (float) $value;
    }
    if (proxmox_custom_optionHasOverride($params, 'RAM')) { $resources['ramMB'] *= 1024; }
    if (!proxmox_custom_optionHasOverride($params, 'NetworkSpeed')) { $resources['rate'] /= 8; }
    foreach (['cpu', 'ramMB', 'diskGB', 'template'] as $name) {
        if (!is_finite($resources[$name]) || $resources[$name] > PHP_INT_MAX || floor($resources[$name]) !== $resources[$name]) { throw new Exception("{$name} must be an integer."); }
        $resources[$name] = (int) $resources[$name];
    }
    $policyRaw = trim((string) proxmox_custom_GetOption($params, 'OSMinimumPolicy', ''));
    if ($policyRaw !== '') {
        $policy = json_decode($policyRaw, true);
        if (!is_array($policy) || json_last_error() !== JSON_ERROR_NONE) { throw new Exception('OSMinimumPolicy must be a JSON object keyed by template ID.'); }
        foreach ($policy as $templateId => $minimum) {
            if (!ctype_digit((string) $templateId) || !is_array($minimum) || array_diff(array_keys($minimum), ['cpu', 'ramMB', 'diskGB'])) {
                throw new Exception('Invalid OSMinimumPolicy template or resource key.');
            }
            foreach ($minimum as $key => $value) {
                if (!is_numeric($value) || (float) $value <= 0 || floor((float) $value) !== (float) $value) { throw new Exception('OS minima must be positive integers.'); }
                if ((int) $templateId === $resources['template'] && $resources[$key] < (float) $value) {
                    throw new Exception(proxmox_custom_minimumMessage($key, (int) $value));
                }
            }
        }
    }
    if ($template !== null) {
        if (empty($template['template'])) { throw new Exception('Selected VM is not a template.'); }
        $base = proxmox_custom_diskSizeGB($template);
        if ($resources['diskGB'] < $base) { throw new Exception(proxmox_custom_minimumMessage('diskGB', $base)); }
    }
    return $resources;
}

function proxmox_custom_diskSizeGB(array $config)
{
    if (!isset($config['scsi0']) || !preg_match('/(?:^|,)size=(\d+(?:\.\d+)?)([KMGT])(?:,|$)/i', $config['scsi0'], $match)) {
        throw new Exception('Cannot verify scsi0 size; provisioning aborted.');
    }
    return (float) $match[1] * ['K' => 1 / 1048576, 'M' => 1 / 1024, 'G' => 1, 'T' => 1024][strtoupper($match[2])];
}

function proxmox_custom_validateNetwork(array $network)
{
    [$mac, $ip, $bridge, $mtu, $privateIP] = $network;
    if (!preg_match('/^[0-9a-f]{2}(?::[0-9a-f]{2}){5}$/i', $mac) || !filter_var($ip, FILTER_VALIDATE_IP)
        || !preg_match('/^[a-zA-Z][a-zA-Z0-9_.-]{0,14}$/', $bridge)
        || ($mtu !== null && ($mtu < 576 || $mtu > 9000))
        || ($privateIP !== null && !filter_var($privateIP, FILTER_VALIDATE_IP))) {
        throw new Exception('Invalid MAC, public/private IP, bridge or MTU in assigned network pool.');
    }
}

function proxmox_custom_preflight(array $params, $preferredMac = '', $preferredIP = '', $excludeVmid = 0)
{
    proxmox_custom_validateServiceFields((int) $params['serviceid']);
    $h = $params['serverhostname']; $id = $params['serverusername']; $secret = $params['serverpassword'];
    $node = proxmox_custom_GetOption($params, 'Node');
    if (!is_string($node) || !preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.-]*$/', $node)) { throw new Exception('Invalid target node.'); }
    $resources = proxmox_custom_validateResources($params);
    $pool = trim((string) proxmox_custom_GetOption($params, 'ConsolePool', ''));
    if ($pool !== '') {
        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]*$/D', $pool)) { throw new Exception('Invalid console pool.'); }
        proxmox_custom_apiRequest($h, $id, $secret, 'GET', '/pools/' . $pool);
    }
    $template = proxmox_custom_apiRequest($h, $id, $secret, 'GET', "/nodes/{$node}/qemu/{$resources['template']}/config");
    $resources = proxmox_custom_validateResources($params, $template);
    $network = proxmox_custom_getAvailableMAC($params['serverid'], $h, $id, $secret, $node,
        $preferredMac, $preferredMac !== '', $preferredIP, $params['serviceid'], $excludeVmid);
    proxmox_custom_validateNetwork($network);
    $bridges = proxmox_custom_apiRequest($h, $id, $secret, 'GET', "/nodes/{$node}/network");
    $bridgeFound = false;
    foreach ($bridges as $bridge) {
        if (($bridge['iface'] ?? '') === $network[2] && in_array($bridge['type'] ?? '', ['bridge', 'OVSBridge'], true)) { $bridgeFound = true; }
    }
    if (!$bridgeFound) { throw new Exception('Assigned bridge does not exist on the target node.'); }
    $prefix = trim((string) proxmox_custom_GetOption($params, 'IsolationGroupPrefix', ''));
    if ($prefix !== '') {
        $groups = proxmox_custom_apiRequest($h, $id, $secret, 'GET', '/cluster/firewall/groups');
        if (!in_array($prefix . $network[2], array_column($groups, 'group'), true)) { throw new Exception('Required isolation security group does not exist.'); }
    }
    return [$resources, $network, $node];
}

function proxmox_custom_serviceAction(array $params, $action)
{
    try {
        return proxmox_custom_withLock('service:' . (int) $params['serviceid'], function () use ($params, $action) {
            if (in_array($action, ['Start', 'Stop', 'Reboot', 'Reinstall'], true)) {
                proxmox_custom_requireClientAction($params);
            }
            if ($action !== 'CreateAccount') { proxmox_custom_assertVmOwnership($params); }
            if (in_array($action, ['SuspendAccount', 'TerminateAccount', 'Reinstall'], true)) {
                proxmox_custom_revokeConsoleSessions($params);
            }
            if (in_array($action, ['Start', 'Reboot', 'UnsuspendAccount'], true)) {
                proxmox_custom_ensureProvisioningTable();
                $attempt = Capsule::table('mod_proxmox_provisioning')->where('service_id', (int) $params['serviceid'])->first();
                if ($attempt && $attempt->stage !== 'complete') { throw new Exception('Provisioning is incomplete. Recover it before starting this VM.'); }
            }
            return call_user_func('proxmox_custom_' . $action . 'Locked', $params);
        });
    } catch (Throwable $e) { return 'Error: ' . $e->getMessage(); }
}
function proxmox_custom_CreateAccountLocked(array $params)
{
    $serviceId = (int) $params['serviceid'];
    $h = $params['serverhostname']; $id = $params['serverusername']; $secret = $params['serverpassword'];
    if ($serviceId < 100) { throw new Exception('Service IDs below 100 require an explicit VMID allocation policy.'); }
    proxmox_custom_ensureProvisioningTable();
    $row = Capsule::table('mod_proxmox_provisioning')->where('service_id', $serviceId)->first();
    $vmid = $row ? (int) $row->vmid : $serviceId;
    $exists = proxmox_custom_vmidExists($h, $id, $secret, $vmid);
    $node = proxmox_custom_GetOption($params, 'Node');
    if ($row && ((int) $row->server_id !== (int) $params['serverid'] || (int) $row->template_id !== (int) proxmox_custom_GetOption($params, 'TemplateID', 100))) {
        throw new Exception('Pending provisioning belongs to a different server/template; operator review required.');
    }
    if ($exists) {
        if (!$row) { throw new Exception("VMID {$vmid} already exists without provisioning ownership; refusing to adopt it."); }
        if ($row->stage === 'reinstall-pending') { throw new Exception('The original VM still exists. Resume its explicit reinstall or terminate; do not adopt it as a new clone.'); }
        $node = proxmox_custom_resolveVMNode($h, $id, $secret, $vmid, $node);
        $config = proxmox_custom_apiRequest($h, $id, $secret, 'GET', "/nodes/{$node}/qemu/{$vmid}/config");
        if (($config['description'] ?? '') !== $row->marker) { throw new Exception('VM ownership marker mismatch; operator review required.'); }
        if (!empty($config['lock'])) { throw new Exception('Owned clone is still locked; retry after its Proxmox task completes.'); }
        if ($row->stage === 'complete') { return 'success'; }
    } elseif ($row && $row->stage !== 'reserved') {
        throw new Exception('Previous clone outcome is uncertain or VM was removed; operator review required before retrying.');
    }
    $preferred = $row && $row->network ? json_decode($row->network, true) : null;
    if (!$row) {
        Capsule::table('mod_proxmox_provisioning')->insert([
            'service_id' => $serviceId, 'server_id' => (int) $params['serverid'], 'vmid' => $vmid,
            'template_id' => (int) proxmox_custom_GetOption($params, 'TemplateID', 100),
            'marker' => 'whmcs:' . $serviceId . ':' . bin2hex(random_bytes(24)), 'stage' => 'reserved', 'network' => null,
        ]);
        $row = Capsule::table('mod_proxmox_provisioning')->where('service_id', $serviceId)->first();
    }
    try {
        [$resources, $network, $targetNode] = proxmox_custom_preflight($params,
            $preferred[0] ?? ($params['__preferredMac'] ?? ''), $preferred[1] ?? ($params['__preferredIP'] ?? ''), $exists ? $vmid : 0);
        if (!$exists) {
            $node = $targetNode;
            // Persist BEFORE sending the clone. Description is set atomically by Proxmox's clone endpoint.
            Capsule::table('mod_proxmox_provisioning')->where('service_id', $serviceId)->update(['stage' => 'clone-requested']);
            proxmox_custom_cloneVM($h, $id, $secret, $node, $resources['template'], $vmid, 'vm' . $serviceId, $row->marker,
                trim((string) proxmox_custom_GetOption($params, 'ConsolePool', '')));
        }
        $config = proxmox_custom_apiRequest($h, $id, $secret, 'GET', "/nodes/{$node}/qemu/{$vmid}/config");
        if (($config['description'] ?? '') !== $row->marker || !empty($config['lock'])) { throw new Exception('Clone ownership/lock verification failed.'); }
        Capsule::table('mod_proxmox_provisioning')->where('service_id', $serviceId)->update(['stage' => 'configuring']);
        proxmox_custom_saveVMDetails($serviceId, $vmid);
        if (proxmox_custom_getVMStatus($h, $id, $secret, $node, $vmid) !== 'stopped') { proxmox_custom_stopVM($h, $id, $secret, $node, $vmid); }
        proxmox_custom_resizeDisk($h, $id, $secret, $node, $vmid, 'scsi0', $resources['diskGB']);
        [$mac, $publicIP, $bridge, $mtu, $privateIP] = $network;
        proxmox_custom_configureVM($h, $id, $secret, $node, $vmid, $resources['cpu'], $resources['ramMB'], $params['userid'], $params['password'],
            $mac, $bridge, $mtu, $privateIP, proxmox_custom_GetOption($params, 'IsolationGroupPrefix', ''));
        proxmox_custom_setNetworkSpeed($h, $id, $secret, $node, $vmid, $resources['rate']);
        proxmox_custom_updateServiceDetails($serviceId, $params['userid'], $publicIP, proxmox_custom_GetOption($params, 'HostnameSuffix', '.vps.example.com'));
        proxmox_custom_startVM($h, $id, $secret, $node, $vmid);
        // Only a fully protected, running VM boots with its node (Create, owned retries, Reinstall).
        proxmox_custom_setOnBoot($h, $id, $secret, $node, $vmid, true);
        Capsule::table('mod_proxmox_provisioning')->where('service_id', $serviceId)->update(['stage' => 'complete']);
        return 'success';
    } catch (Throwable $e) {
        // Retain owned VM and reservation for a verified retry. Never delete as rollback.
        logModuleCall('proxmox_custom', __FUNCTION__, ['serviceid' => $serviceId], $e->getMessage(), null);
        throw $e;
    }
}

function proxmox_custom_reserveNetwork($serviceId, array $network)
{
    proxmox_custom_validateNetwork($network);
    // A provisioning row must precede selection, including retries and reinstalls.
    if (!Capsule::table('mod_proxmox_provisioning')->where('service_id', (int) $serviceId)->first()) {
        throw new Exception('Missing durable provisioning record for network reservation.');
    }
    Capsule::connection()->transaction(function () use ($serviceId, $network) {
        Capsule::table('mod_proxmox_provisioning')->where('service_id', (int) $serviceId)->update(['network' => json_encode($network)]);
        proxmox_custom_reserveServiceIP($serviceId, $network[1]);
    });
}
