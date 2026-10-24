<?php

if (!defined("WHMCS")) {
    die("This file cannot be accessed directly");
}

// Use WHMCS's database facade
use WHMCS\Database\Capsule;
require_once __DIR__ . '/api.php';
require_once __DIR__ . '/access.php';
require_once __DIR__ . '/lifecycle.php';
    // Import necessary classes
    use WHMCS\ClientArea;

// Hooks may load this entrypoint before WHMCS includes it again for a service.
// Keep declarations conditional so repeated includes cannot redeclare callbacks.
if (!function_exists('proxmox_custom_MetaData')) {
function proxmox_custom_MetaData()
{
    return [
        'DisplayName' => 'Proxmox Custom Provisioning Module with API Token',
        'APIVersion' => '1.1',
        'RequiresServer' => true,
    ];
}

function proxmox_custom_ConfigOptions()
{
    return [
        'TemplateID' => [
            'Type' => 'text',
            'Size' => '5',
            'Default' => '100',
            'Description' => 'The VMID of the template VM to clone',
        ],
        'Node' => [
            'Type' => 'text',
            'Size' => '20',
            'Default' => 'proxmox-node',
            'Description' => 'The Proxmox node name',
        ],
        // CPU Cores
        'CPUCores' => [
            'Type' => 'dropdown',
            'Options' => [
                '1' => '1 Core',
                '2' => '2 Cores',
                '4' => '4 Cores',
                '8' => '8 Cores',
            ],
            'Default' => '2',
            'Description' => 'Number of CPU cores',
        ],
        // RAM
        'RAM' => [
            'Type' => 'dropdown',
            'Options' => [
                '2048' => '2 GB',
                '3072' => '3 GB',
                '4096' => '4 GB',
                '8192' => '8 GB',
                '16384' => '16 GB',
            ],
            'Default' => '2048',
            'Description' => 'Amount of RAM in MB',
        ],
        // Disk Size
        'DiskSize' => [
            'Type' => 'dropdown',
            'Options' => [
                '20' => '20 GB',
                '40' => '40 GB',
                '80' => '80 GB',
                '160' => '160 GB',
            ],
            'Default' => '20',
            'Description' => 'Disk size in GB',
        ],
        'NetworkSpeed' => [
            'Type' => 'dropdown',
            'Options' => [
                '10'    => '10 Mbps',
                '20'    => '20 Mbps',
                '100'   => '100 Mbps',
                '500'   => '500 Mbps',
                '1000' => '1 Gbps',
            ],
            'Default' => '20',
            'Description' => 'Network speed in Mbps',
        ],
        'EnableConsole' => [
            'Type' => 'yesno',
            'Description' => 'Allow clients to access the VM console from the client area',
        ],
        'HostnameSuffix' => [
            'Type' => 'text',
            'Size' => '30',
            'Default' => '.vps.example.com',
            'Description' => 'Hostname suffix for VMs, e.g. .vps.example.com',
        ],
        // OJO: proxmox_custom_GetOption() resuelve cada opcion por su POSICION en este
        // array (configoption1, configoption2, ...). Las opciones nuevas van al FINAL;
        // insertarlas en el medio corre a todas las siguientes y rompe los productos ya
        // configurados.
        'IsolationGroupPrefix' => [
            'Type' => 'text',
            'Size' => '20',
            'Default' => '',
            'Description' => 'Optional. Prefix of the cluster.fw security group applied to each VM, as &lt;prefix&gt;&lt;bridge&gt; (e.g. "vps-" + "vlan10" = group "vps-vlan10"). The group must already exist in cluster.fw. Leave empty to skip network isolation.',
        ],
        'OSMinimumPolicy' => [
            'Type' => 'text', 'Size' => '80', 'Default' => '',
            'Description' => 'Opt-in JSON minima for new orders, creates and reinstalls. Example with illustrative template ID 100: {&quot;100&quot;:{&quot;cpu&quot;:2,&quot;ramMB&quot;:3072,&quot;diskGB&quot;:20}}. Empty adds no OS-specific minimum; actual template disk size is always enforced.',
        ],
        'ConsolePool' => [
            'Type' => 'text', 'Size' => '30', 'Default' => '',
            'Description' => 'Existing Proxmox VM pool for console-only broker ACLs. New clones join this pool. Leave empty only when console ACLs are maintained separately.',
        ],
    ];
}

function proxmox_custom_TestConnection(array $params)
{
    try {
        proxmox_custom_apiRequest($params['serverhostname'], $params['serverusername'], $params['serverpassword'], 'GET', '/cluster/resources', ['type'=>'vm'], 20);
        return ['success'=>true];
    } catch (Throwable $e) { return ['success'=>false, 'error'=>$e->getMessage()]; }
}

function proxmox_custom_CreateAccount(array $params)
{
    return proxmox_custom_serviceAction($params, 'CreateAccount');
}

function proxmox_custom_SuspendAccount(array $params)
{
    return proxmox_custom_serviceAction($params, 'SuspendAccount');
}

function proxmox_custom_UnsuspendAccount(array $params)
{
    return proxmox_custom_serviceAction($params, 'UnsuspendAccount');
}

function proxmox_custom_TerminateAccount(array $params)
{
    return proxmox_custom_serviceAction($params, 'TerminateAccount');
}


// --- HELPER FUNCTIONS --- //

/**
 * Waits for a Proxmox task to complete by polling its status.
 *
 * @param string $hostname
 * @param string $apiTokenID
 * @param string $apiTokenSecret
 * @param string $node
 * @param string $upid The task ID (UPID) to monitor.
 * @param int $timeout Timeout in seconds.
 * @return bool
 * @throws Exception
 */
function proxmox_custom_waitForTaskCompletion($hostname, $apiTokenID, $apiTokenSecret, $node, $upid, $timeout = 300)
{
    if (!is_string($upid) || !preg_match('/^UPID:([A-Za-z0-9_.-]+):/', $upid, $match)) {
        throw new RuntimeException('Proxmox did not return a valid task identifier.');
    }
    $node = $match[1];
    $deadline = microtime(true) + max(1, (int) $timeout);
    do {
        $remaining = max(1, (int) ceil($deadline - microtime(true)));
        $status = proxmox_custom_apiRequest($hostname, $apiTokenID, $apiTokenSecret, 'GET',
            '/nodes/' . rawurlencode($node) . '/tasks/' . rawurlencode($upid) . '/status', [], min(30, $remaining));
        if (($status['status'] ?? '') === 'stopped') {
            if (($status['exitstatus'] ?? '') !== 'OK') { throw new RuntimeException('Proxmox task failed. Inspect the task in the administrator panel.'); }
            return true;
        }
        if (($status['status'] ?? '') !== 'running') { throw new RuntimeException('Invalid Proxmox task status.'); }
        if (microtime(true) >= $deadline) { break; }
        usleep(500000);
    } while (microtime(true) < $deadline);
    throw new RuntimeException('Timed out waiting for Proxmox task; verify its state before retrying.');
}

/**
 * Retrieves the status of a specific Proxmox task.
 *
 * @param string $hostname
 * @param string $apiTokenID
 * @param string $apiTokenSecret
 * @param string $node
 * @param string $upid The task ID (UPID).
 * @return array
 * @throws Exception
 */

// Function to check if a user exists
function proxmox_custom_userExists($hostname, $apiTokenID, $apiTokenSecret, $userid)
{
    foreach (proxmox_custom_apiRequest($hostname, $apiTokenID, $apiTokenSecret, 'GET', '/access/users') as $user) {
        if (($user['userid'] ?? '') === $userid) { return true; }
    }
    return false;
}

// Function to remove permissions from a user for a VM
function proxmox_custom_removePermissions($hostname, $apiTokenID, $apiTokenSecret, $userid, $path, $roleid)
{
    proxmox_custom_apiRequest($hostname, $apiTokenID, $apiTokenSecret, 'PUT', '/access/acl', ['path'=>$path, 'users'=>$userid, 'roles'=>$roleid, 'propagate'=>0, 'delete'=>1]);
    return true;
}

// Function to check if a user has permissions elsewhere

// Function to delete a user

// Function to check if a VM is running
function proxmox_custom_isVMRunning($hostname, $apiTokenID, $apiTokenSecret, $node, $vmid)
{
    return proxmox_custom_getVMStatus($hostname, $apiTokenID, $apiTokenSecret, $node, $vmid) === 'running';
}

// Function to stop a VM
function proxmox_custom_stopVM($hostname, $apiTokenID, $apiTokenSecret, $node, $vmid)
{
    $upid = proxmox_custom_apiRequest($hostname, $apiTokenID, $apiTokenSecret, 'POST', proxmox_custom_vmPath($node, $vmid) . '/status/stop');
    return proxmox_custom_waitForTaskCompletion($hostname, $apiTokenID, $apiTokenSecret, $node, $upid);
}


// Function to destroy a VM
function proxmox_custom_destroyVM($hostname, $apiTokenID, $apiTokenSecret, $node, $vmid)
{
    $upid = proxmox_custom_apiRequest($hostname, $apiTokenID, $apiTokenSecret, 'DELETE', proxmox_custom_vmPath($node, $vmid));
    return proxmox_custom_waitForTaskCompletion($hostname, $apiTokenID, $apiTokenSecret, $node, $upid);
}

/**
 * Checks whether a VMID already exists in the Proxmox cluster.
 *
 * @param string $hostname
 * @param string $apiTokenID
 * @param string $apiTokenSecret
 * @param int|string $vmid The VMID to check.
 * @return bool True if the VMID already exists.
 * @throws Exception on API failure.
 */
function proxmox_custom_vmidExists($hostname, $apiTokenID, $apiTokenSecret, $vmid)
{
    foreach (proxmox_custom_apiRequest($hostname, $apiTokenID, $apiTokenSecret, 'GET', '/cluster/resources', ['type'=>'vm']) as $vm) {
        if ((int) ($vm['vmid'] ?? 0) === (int) $vmid) { return true; }
    }
    return false;
}

function proxmox_custom_cloneVM($hostname, $apiTokenID, $apiTokenSecret, $node, $templateId, $newVMID, $vmName, $ownershipMarker = '', $pool = '')
{
    $fields = ['newid' => $newVMID, 'name' => $vmName, 'full' => 1, 'target' => $node];
    if ($ownershipMarker !== '') { $fields['description'] = $ownershipMarker; }
    if ($pool !== '') { $fields['pool'] = $pool; }
    $upid = proxmox_custom_apiRequest($hostname, $apiTokenID, $apiTokenSecret, 'POST', "/nodes/{$node}/qemu/{$templateId}/clone", $fields);
    if (!is_string($upid) || strpos($upid, 'UPID:') !== 0) { throw new Exception('Clone returned no valid task ID.'); }
    proxmox_custom_waitForTaskCompletion($hostname, $apiTokenID, $apiTokenSecret, $node, $upid);
    return true;
}

// Function to configure VM
function proxmox_custom_configureVM($hostname, $apiTokenID, $apiTokenSecret, $node, $vmid, $cpuCores, $ram, $userId, $password, $macAddress, $bridge = 'vmbr1', $mtu = null, $privateIP = null, $isolationGroupPrefix = '')
{
    
    $cloudInitUser     = 'client' . $userId;
    $cloudInitPassword = $password;
    
    // Updated NetConfig logic to support custom bridge and optional MTU
    // firewall=1 activa el firewall por NIC de Proxmox. Junto con las opciones que
    // escribe proxmox_custom_configureVMFirewall() al final de esta funcion, eso da
    // macfilter (una sola MAC por adapter, mata bridges internos del guest).
    // OJO: sin ese .fw con policy_in=ACCEPT el VPS queda inalcanzable, porque la
    // politica por defecto de Proxmox es DROP.
    $netConfig = "virtio={$macAddress},bridge={$bridge},firewall=1";
    if ($mtu) {
        $netConfig .= ",mtu={$mtu}";
    }

    $postFieldsArray = [
        'cores'      => $cpuCores,
        'memory'     => $ram,
        'ciuser'     => $cloudInitUser,
        'cipassword' => $cloudInitPassword,
        'agent'      => 1,
        'net0'       => $netConfig,
    ];

    $upid = proxmox_custom_apiRequest($hostname, $apiTokenID, $apiTokenSecret, 'PUT', "/nodes/{$node}/qemu/{$vmid}/config", $postFieldsArray);
    if (is_string($upid) && strpos($upid, 'UPID:') === 0) {
        proxmox_custom_waitForTaskCompletion($hostname, $apiTokenID, $apiTokenSecret, $node, $upid);
    }

    logModuleCall('proxmox_custom', __FUNCTION__, 'Configure VM Success', ['vmid' => $vmid, 'status' => 'Configurations applied successfully'], null);

    // Never start a VM when an explicitly configured anti-spoofing IP cannot be installed.
    $ipfilter = 0;
    if (!empty($privateIP)) {
        if (!proxmox_custom_configureVMIPFilter($hostname, $apiTokenID, $apiTokenSecret, $node, $vmid, $privateIP)) {
            throw new Exception('Required private IP anti-spoofing filter was not applied.');
        }
        $ipfilter = 1;
    }

    if (!proxmox_custom_configureVMFirewall($hostname, $apiTokenID, $apiTokenSecret, $node, $vmid, $ipfilter)) {
        throw new Exception('Required VM firewall options were not applied.');
    }
    if (trim((string) $isolationGroupPrefix) !== '' && !proxmox_custom_configureVMIsolation($hostname, $apiTokenID, $apiTokenSecret, $node, $vmid, $bridge, $isolationGroupPrefix)) {
        throw new Exception('Required VM isolation was not applied.');
    }

    return true;
}

/**
 * Aisla al VPS del resto de la red interna: bloquea todo destino RFC1918 salvo el
 * gateway de su propia VLAN y el DNS. Las IPs publicas NO se tocan, caen en el
 * catch-all de policy_out ACCEPT, asi que el outbound normal del cliente sigue igual.
 *
 * Por que aca y no con "bridge link set isolated on": ese flag es LOCAL AL HOST, asi
 * que dos clientes en nodos distintos se siguen viendo por el trunk. Una regla en el
 * firewall de la VM aplica siempre, migre donde migre, y ademas cubre el acceso a la
 * infraestructura propia (gestion, overlays WireGuard).
 *
 * El ruleset vive en cluster.fw como security group, uno por bridge/VLAN, y aca solo
 * se agrega la referencia al grupo: cambiar el aislamiento se hace en un solo lugar en
 * vez de en cada VPS. El nombre sale de la opcion IsolationGroupPrefix del producto,
 * concatenada con el bridge (prefijo "vps-" + bridge "vlan10" = grupo "vps-vlan10").
 * Vacia = sin aislamiento, que es el default para no asumir la red de nadie.
 *
 * Al armar el grupo, tener en cuenta que un DROP de todo RFC1918 tiene que incluir
 * 10.0.0.0/8 si ahi viven tuneles (WireGuard y demas), y dejar como excepcion el
 * gateway de la VLAN y el resolver DNS, o el VPS queda sin red utilizable.
 */
function proxmox_custom_configureVMIsolation($hostname, $apiTokenID, $apiTokenSecret, $node, $vmid, $bridge, $groupPrefix = '')
{
    $group = trim($groupPrefix) . $bridge;
    if (trim($groupPrefix) === '') { return false; }
    $path = proxmox_custom_vmPath($node,$vmid).'/firewall/rules';
    foreach (proxmox_custom_apiRequest($hostname,$apiTokenID,$apiTokenSecret,'GET',$path) as $rule) {
        if (($rule['type']??'') === 'group' && ($rule['action']??'') === $group) {
            if (empty($rule['enable'])) { proxmox_custom_apiRequest($hostname,$apiTokenID,$apiTokenSecret,'PUT',$path.'/'.(int)$rule['pos'],['enable'=>1]); }
            return true;
        }
    }
    proxmox_custom_apiRequest($hostname,$apiTokenID,$apiTokenSecret,'POST',$path,['type'=>'group','action'=>$group,'enable'=>1]);
    return true;
}

/**
 * Crea el ipset ipfilter-net0 de la VM con su IP privada. Eso es lo que habilita en
 * Proxmox el anti-spoofing de IP de origen Y el de ARP: la regla
 * "-p ARP --arp-ip-src <ip> -j RETURN / -j DROP" de la cadena tap<vmid>i0-OUT-ARP sale
 * de este ipset, NO del macfilter. El macfilter es solo "-s ! <mac> -j DROP".
 *
 * La IP privada no la inventa el modulo: viene del cuarto campo del pool assignedips,
 * que refleja la reserva DHCP de esa MAC.
 *
 * ATENCION: el que llama solo debe prender ipfilter si esto devolvio true. Con
 * ipfilter=1 y el ipset vacio, Proxmox dropea TODO el trafico saliente del VPS.
 */
function proxmox_custom_configureVMIPFilter($hostname, $apiTokenID, $apiTokenSecret, $node, $vmid, $privateIP, $nic = 'net0')
{
    if (!filter_var($privateIP,FILTER_VALIDATE_IP) || !preg_match('/^net[0-9]+$/D',$nic)) { throw new RuntimeException('Invalid IP filter parameters.'); }
    $path = proxmox_custom_vmPath($node,$vmid).'/firewall/ipset';
    $name = 'ipfilter-'.$nic;
    $sets = proxmox_custom_apiRequest($hostname,$apiTokenID,$apiTokenSecret,'GET',$path);
    if (!in_array($name,array_column($sets,'name'),true)) { proxmox_custom_apiRequest($hostname,$apiTokenID,$apiTokenSecret,'POST',$path,['name'=>$name]); }
    $path .= '/'.$name;
    $entries = proxmox_custom_apiRequest($hostname,$apiTokenID,$apiTokenSecret,'GET',$path);
    $normalized = $privateIP . (strpos($privateIP,':')===false ? '/32' : '/128');
    foreach ($entries as $entry) {
        if (!in_array($entry['cidr']??'',[$privateIP,$normalized],true) || !empty($entry['nomatch'])) {
            throw new RuntimeException('Existing IP filter has unexpected entries. Manual review required.');
        }
    }
    if (!$entries) { proxmox_custom_apiRequest($hostname,$apiTokenID,$apiTokenSecret,'POST',$path,['cidr'=>$privateIP]); }
    $entries = proxmox_custom_apiRequest($hostname,$apiTokenID,$apiTokenSecret,'GET',$path);
    if (count($entries)!==1 || !in_array($entries[0]['cidr']??'',[$privateIP,$normalized],true) || !empty($entries[0]['nomatch'])) {
        throw new RuntimeException('IP filter could not be verified.');
    }
    return true;
}

/**
 * Configura el firewall por VM de Proxmox con anti-spoofing de capa 2.
 *
 * macfilter descarta toda trama cuya MAC de origen no sea la asignada a la NIC:
 * eso es "una MAC por adapter" y ademas inutiliza cualquier bridge interno que el
 * cliente arme dentro del guest, obligandolo a NATear detras de su unica identidad.
 *
 * ipfilter llega como parametro y filtra por IP de ORIGEN (y por ARP). Solo puede
 * venir en 1 si el que llama ya creo y VERIFICO el ipset ipfilter-net0 con la IP
 * privada: con ipfilter=1 y el ipset vacio, Proxmox dropea todo el saliente del VPS.
 * La IP privada sale del cuarto campo del pool assignedips (la reserva DHCP), asi
 * que el alta ya no depende de scripts/aplicar-antispoof-desde-kea.ps1.
 *
 * policy_in / policy_out en ACCEPT hacen que habilitar el firewall no cambie el
 * comportamiento de red del VPS. Lo unico que dropea es el anti-spoofing.
 */
function proxmox_custom_configureVMFirewall($hostname, $apiTokenID, $apiTokenSecret, $node, $vmid, $ipfilter = 0)
{
    proxmox_custom_apiRequest($hostname,$apiTokenID,$apiTokenSecret,'PUT',proxmox_custom_vmPath($node,$vmid).'/firewall/options',
        ['enable'=>1,'policy_in'=>'ACCEPT','policy_out'=>'ACCEPT','macfilter'=>1,'ipfilter'=>$ipfilter?1:0,'ndp'=>1,'radv'=>0]);
    return true;
}

// Modify the saveVMDetails function to accept $publicIP
function proxmox_custom_saveVMDetails($serviceId, $vmid, $publicIP = null)
{
    proxmox_custom_writeServiceField($serviceId, 'VMID', $vmid);
    if ($publicIP !== null) { proxmox_custom_writeServiceField($serviceId, 'IP', $publicIP); }
}


function proxmox_custom_getUsedServiceIPs($excludeServiceId = 0)
{
    $query = Capsule::table('tblhosting')
        ->whereNotNull('dedicatedip')
        ->where('dedicatedip', '!=', '')
        ->whereNotIn('domainstatus', ['Terminated', 'Cancelled', 'Fraud']);

    if (!empty($excludeServiceId)) {
        $query->where('id', '!=', (int) $excludeServiceId);
    }

    $ips = [];
    foreach ($query->pluck('dedicatedip') as $ip) {
        $normalized = strtolower(trim((string) $ip));
        if ($normalized !== '') {
            $ips[] = $normalized;
        }
    }

    return array_values(array_unique($ips));
}

function proxmox_custom_reserveServiceIP($serviceId, $publicIP)
{
    $publicIP = trim((string) $publicIP);
    if ($publicIP === '') {
        return;
    }

    Capsule::table('tblhosting')
        ->where('id', (int) $serviceId)
        ->update(['dedicatedip' => $publicIP]);
}

function proxmox_custom_getAvailableMAC($serverId, $hostname, $apiTokenID, $apiTokenSecret, $node, $preferredMac = '', $strictPreferredMac = false, $preferredIP = '', $serviceId = 0, $excludeVmid = 0)
{
    if ((int) $serviceId < 1) { throw new Exception('A service ID is required for durable network reservation.'); }
    // One DB-wide pool lock also protects overlapping pools configured under different servers.
    return proxmox_custom_withLock('network-pool', function () use ($serverId, $hostname, $apiTokenID, $apiTokenSecret, $node, $preferredMac, $strictPreferredMac, $preferredIP, $serviceId, $excludeVmid) {
        return proxmox_custom_getAvailableMACLocked($serverId, $hostname, $apiTokenID, $apiTokenSecret, $node, $preferredMac, $strictPreferredMac, $preferredIP, $serviceId, $excludeVmid);
    });
}

function proxmox_custom_extractMACFromNetValue($value)
{
    if (preg_match('/(?:^|,)(?:hwaddr|macaddr)=([0-9a-f]{2}(?::[0-9a-f]{2}){5})(?:,|$)/i', $value, $matches)) {
        return strtolower($matches[1]);
    }
    if (preg_match('/^[A-Za-z][A-Za-z0-9_-]*=([0-9a-f]{2}(?::[0-9a-f]{2}){5})(?:,|$)/i', $value, $matches)) {
        return strtolower($matches[1]);
    }
    if (preg_match('/^([0-9a-f]{2}(?::[0-9a-f]{2}){5})(?:,|$)/i', $value, $matches)) {
        return strtolower($matches[1]);
    }

    return null;
}

function proxmox_custom_extractPrimaryMAC(array $vmConfig)
{
    $netKeys = [];
    foreach ($vmConfig as $key => $value) {
        if (preg_match('/^net\d+$/', $key)) {
            $netKeys[] = $key;
        }
    }

    if (empty($netKeys)) {
        return null;
    }

    natsort($netKeys);
    foreach ($netKeys as $key) {
        $mac = proxmox_custom_extractMACFromNetValue($vmConfig[$key]);
        if ($mac !== null) {
            return $mac;
        }
    }

    return null;
}

function proxmox_custom_getUsedMACs($hostname, $apiTokenID, $apiTokenSecret, $node, $excludeVmid = 0)
{
    // PVE inventory silently filters inaccessible VMs. Require inherited audit of all VM IDs.
    $permissions = proxmox_custom_apiRequest($hostname, $apiTokenID, $apiTokenSecret, 'GET', '/access/permissions', ['path' => '/vms']);
    if ((int) ($permissions['/vms']['VM.Audit'] ?? 0) !== 1) {
        throw new Exception('Complete inherited VM.Audit permission on /vms is required for safe network allocation.');
    }
    $resources = proxmox_custom_apiRequest($hostname, $apiTokenID, $apiTokenSecret, 'GET', '/cluster/resources', ['type' => 'vm']);
    if (!is_array($resources)) { throw new Exception('Cluster inventory unavailable.'); }
    $used = [];
    foreach ($resources as $resource) {
        if (!in_array($resource['type'] ?? '', ['qemu', 'lxc'], true) || (int) ($resource['vmid'] ?? 0) === (int) $excludeVmid) { continue; }
        if (empty($resource['node']) || empty($resource['vmid'])) { throw new Exception('Incomplete cluster VM inventory.'); }
        $config = proxmox_custom_apiRequest($hostname, $apiTokenID, $apiTokenSecret, 'GET', "/nodes/{$resource['node']}/{$resource['type']}/{$resource['vmid']}/config");
        foreach ($config as $key => $value) {
            if (preg_match('/^net\d+$/', $key)) {
                $mac = proxmox_custom_extractMACFromNetValue($value);
                if ($mac === null) { throw new Exception('Cannot verify an existing VM/container MAC; network allocation aborted.'); }
                $used[] = $mac;
            }
        }
    }
    return array_values(array_unique($used));
}


function proxmox_custom_startVM($hostname, $apiTokenID, $apiTokenSecret, $node, $vmid)
{
    $upid = proxmox_custom_apiRequest($hostname, $apiTokenID, $apiTokenSecret, 'POST', proxmox_custom_vmPath($node, $vmid) . '/status/start');
    return proxmox_custom_waitForTaskCompletion($hostname, $apiTokenID, $apiTokenSecret, $node, $upid);
}

/**
 * Start-at-boot follows the WHMCS service status, not the VM power state: active services boot
 * with their node (even if the client powered the VM off), suspended ones stay off.
 */
function proxmox_custom_setOnBoot($hostname, $apiTokenID, $apiTokenSecret, $node, $vmid, $enabled)
{
    $upid = proxmox_custom_apiRequest($hostname, $apiTokenID, $apiTokenSecret, 'PUT', proxmox_custom_vmPath($node, $vmid) . '/config', ['onboot' => $enabled ? 1 : 0]);
    if (is_string($upid) && strpos($upid, 'UPID:') === 0) {
        proxmox_custom_waitForTaskCompletion($hostname, $apiTokenID, $apiTokenSecret, $node, $upid);
    }
}

function proxmox_custom_saveDedicatedIP($serviceId, $publicIP)
{
    logModuleCall('proxmox_custom', __FUNCTION__, 'Saving Dedicated IP', ['serviceId' => $serviceId, 'publicIP' => $publicIP], null);
    Capsule::table('tblhosting')->where('id', $serviceId)->update(['dedicatedip' => $publicIP]);
    logModuleCall('proxmox_custom', __FUNCTION__, 'Dedicated IP Saved Successfully', ['serviceId' => $serviceId, 'publicIP' => $publicIP], null);
    return true;
}

function proxmox_custom_getVMConfig($hostname, $apiTokenID, $apiTokenSecret, $node, $vmid)
{
    $config = proxmox_custom_apiRequest($hostname, $apiTokenID, $apiTokenSecret, 'GET', proxmox_custom_vmPath($node, $vmid) . '/config');
    if (!is_array($config)) { throw new RuntimeException('Invalid VM configuration response.'); }
    return $config;
}

function proxmox_custom_resizeDisk($hostname, $apiTokenID, $apiTokenSecret, $node, $vmid, $disk, $targetSizeGB)
{
    if ($disk !== 'scsi0' || !is_numeric($targetSizeGB) || $targetSizeGB <= 0) { throw new Exception('Invalid target disk size.'); }
    $path = "/nodes/{$node}/qemu/{$vmid}";
    $current = proxmox_custom_diskSizeGB(proxmox_custom_apiRequest($hostname, $apiTokenID, $apiTokenSecret, 'GET', $path . '/config'));
    if ($current > $targetSizeGB) { throw new Exception('Existing disk exceeds requested size; shrinking is unsupported.'); }
    if ($current == $targetSizeGB) { return true; }
    $upid = proxmox_custom_apiRequest($hostname, $apiTokenID, $apiTokenSecret, 'PUT', $path . '/resize', ['disk' => $disk, 'size' => $targetSizeGB . 'G']);
    if (is_string($upid) && strpos($upid, 'UPID:') === 0) { proxmox_custom_waitForTaskCompletion($hostname, $apiTokenID, $apiTokenSecret, $node, $upid); }
    $actual = proxmox_custom_diskSizeGB(proxmox_custom_apiRequest($hostname, $apiTokenID, $apiTokenSecret, 'GET', $path . '/config'));
    if ($actual != $targetSizeGB) { throw new Exception('Disk resize did not reach the contracted size.'); }
    return true;
}

function proxmox_custom_regenerateCloudInit($hostname, $apiTokenID, $apiTokenSecret, $node, $vmid)
{
    proxmox_custom_apiRequest($hostname, $apiTokenID, $apiTokenSecret, 'PUT', proxmox_custom_vmPath($node, $vmid) . '/cloudinit');
    return true;
}

function proxmox_custom_waitForVMStatus($hostname, $apiTokenID, $apiTokenSecret, $node, $vmid, $desiredStatus, $timeout = 300)
{
    $startTime = time();
    while (time() - $startTime < $timeout) {
        $status = proxmox_custom_getVMStatus($hostname, $apiTokenID, $apiTokenSecret, $node, $vmid);
        if ($status === $desiredStatus) {
            return true;
        }
        sleep(5);
    }
    throw new Exception("VM did not reach status '{$desiredStatus}' within {$timeout} seconds.");
}

function proxmox_custom_getVMStatus($hostname, $apiTokenID, $apiTokenSecret, $node, $vmid)
{
    $status = proxmox_custom_apiRequest($hostname, $apiTokenID, $apiTokenSecret, 'GET', proxmox_custom_vmPath($node, $vmid) . '/status/current');
    if (!in_array($status['status'] ?? '', ['running','stopped'], true)) { throw new RuntimeException('Invalid VM status response.'); }
    return $status['status'];
}

function proxmox_custom_getPendingChanges($hostname, $apiTokenID, $apiTokenSecret, $node, $vmid)
{
    return proxmox_custom_apiRequest($hostname, $apiTokenID, $apiTokenSecret, 'GET', proxmox_custom_vmPath($node, $vmid) . '/pending');
}

function proxmox_custom_getVMID($serviceId)
{
    proxmox_custom_ensureProvisioningTable();
    $record = Capsule::table('mod_proxmox_provisioning')->where('service_id', (int) $serviceId)->first();
    if ($record) { $vmid = $record->vmid; }
    else {
        $field = proxmox_custom_serviceField($serviceId, 'VMID');
        if (!$field || !(int) $field->adminonly) { throw new RuntimeException('VMID must be an administrator-only field. Complete the migration first.'); }
        $value = Capsule::table('tblcustomfieldsvalues')->where('fieldid', $field->id)->where('relid', (int) $serviceId)->first();
        $vmid = $value->value ?? '';
    }
    if (!ctype_digit((string) $vmid) || (int) $vmid < 100 || (int) $vmid > 999999999) { throw new RuntimeException('Invalid or missing VMID for this service.'); }
    return (int) $vmid;
}

function proxmox_custom_updateServiceDetails($serviceId, $userId, $publicIP, $hostnameSuffix = '.vps.example.com')
{
    $username = 'client' . $userId;
    $publicIPFormatted = str_replace('.', '-', $publicIP);
    $hostname = "Host_{$publicIPFormatted}{$hostnameSuffix}";

    Capsule::table('tblhosting')->where('id', $serviceId)->update(['username' => $username, 'domain' => $hostname,]);
    logModuleCall('proxmox_custom', __FUNCTION__, 'Updated Service Details', ['serviceId' => $serviceId, 'username' => $username, 'hostname' => $hostname,], null);
}

function proxmox_custom_GetOption(array $params, $id, $default = null)
{
    // Only WHMCS-resolved paid resource options may override administrator settings.
    if (in_array($id, ['TemplateID', 'CPUCores', 'RAM', 'DiskSize', 'NetworkSpeed'], true)) {
        foreach (($params['configoptions'] ?? []) as $optionName => $value) {
            if (explode('|', $optionName, 2)[0] === $id) { return $value; }
        }
    }
    $options = proxmox_custom_ConfigOptions();
    $i = 0;
    foreach ($options as $key => $value) {
        $i++;
        if ($key === $id) {
            if (isset($params['configoption' . $i]) && $params['configoption' . $i] !== '') {
                return $params['configoption' . $i];
            }
            break;
        }
    }
    return $default;
}

function proxmox_custom_setNetworkSpeed($hostname, $apiTokenID, $apiTokenSecret, $node, $vmid, $networkSpeed)
{
    $config = proxmox_custom_getVMConfig($hostname, $apiTokenID, $apiTokenSecret, $node, $vmid);
    if (!isset($config['net0']) || !is_numeric($networkSpeed) || $networkSpeed <= 0) { throw new RuntimeException('Invalid network speed or missing net0.'); }
    $network = preg_replace('/,rate=[^,]*/', '', $config['net0']) . ',rate=' . (float) $networkSpeed;
    proxmox_custom_apiRequest($hostname, $apiTokenID, $apiTokenSecret, 'PUT', proxmox_custom_vmPath($node,$vmid).'/config', ['net0'=>$network]);
    return true;
}

// --- ADMIN AREA FUNCTIONS --- //

function proxmox_custom_AdminServicesTabFields(array $params)
{
    try {
        $vmid = proxmox_custom_getVMID($params['serviceid']);
        $publicIP = proxmox_custom_getPublicIP($params['serviceid']);
        return [
            'Proxmox VMID' => $vmid,
            'Public IP' => $publicIP,
        ];
    } catch (Exception $e) {
        return [
            'Proxmox VM Info' => 'Could not retrieve VM details: ' . $e->getMessage(),
        ];
    }
}

function proxmox_custom_AdminCustomButtonArray()
{
    return [
        "Start VM" => "Start",
        "Stop VM"  => "Stop",
        "Reboot VM" => "Reboot",
    ];
}


// --- CLIENT AREA FUNCTIONS --- //

function proxmox_custom_FixPermissions(array $params)
{
    return 'Direct Proxmox client permissions are no longer granted. Follow the console gateway migration guide.';
}

function proxmox_custom_Start(array $params)
{
    return proxmox_custom_serviceAction($params, 'Start');
}

function proxmox_custom_Stop(array $params)
{
    return proxmox_custom_serviceAction($params, 'Stop');
}

function proxmox_custom_ClientArea(array $params)
{
    $errorMessage = '';
    $vmStatus = 'Unknown';
    $cpuUsage = 0;
    $ramUsage = 0;
    $ramTotal = 0;
    $publicIP = 'Unknown';
    $rrdData = [];
    $vmid = '';
    $node = '';

    try {
        $serverHostname = $params['serverhostname'];
        $apiTokenID     = $params['serverusername'];
        $apiTokenSecret = $params['serverpassword'];
        $nodeConfigured = proxmox_custom_GetOption($params, 'Node');
        $serviceId      = $params['serviceid'];
        $vmid           = proxmox_custom_getVMID($serviceId);
        $node           = proxmox_custom_resolveVMNode($serverHostname, $apiTokenID, $apiTokenSecret, $vmid, $nodeConfigured);

        // Get standard resource usage
        $vmResources = proxmox_custom_getVMResourceUsage($serverHostname, $apiTokenID, $apiTokenSecret, $node, $vmid);
        $vmStatus = $vmResources['status'];
        $cpuUsage = $vmResources['cpu'];
        $ramUsage = $vmResources['mem'];
        $ramTotal = $vmResources['maxmem'];
        $publicIP = proxmox_custom_getPublicIP($serviceId);

        // Fetch RRD data for graphs
        $rrdData = proxmox_custom_getVMRRDData($serverHostname, $apiTokenID, $apiTokenSecret, $node, $vmid, 'hour');

    } catch (Exception $e) {
        $errorMessage = $e->getMessage();
    }

    if (empty($_SESSION['proxmox_custom_csrf'])) { $_SESSION['proxmox_custom_csrf'] = bin2hex(random_bytes(32)); }
    $consoleEnabled = proxmox_custom_GetOption($params, 'EnableConsole', '') === 'on';

    return [
        'templatefile' => 'clientarea',
        'vars' => [
            'proxmoxCsrf' => $_SESSION['proxmox_custom_csrf'],
            'vmStatus'        => ucfirst($vmStatus),
            'cpuUsage'        => $cpuUsage,
            'ramUsage'        => $ramUsage,
            'ramTotal'        => $ramTotal,
            'publicIP'        => $publicIP,
            'serviceid'       => $params['serviceid'],
            'errorMessage'    => $errorMessage,
            'rrdData'         => json_encode($rrdData, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT),
            'consoleEnabled'  => $consoleEnabled,
        ],
    ];
}

function proxmox_custom_getVMRRDData($hostname, $apiTokenID, $apiTokenSecret, $node, $vmid, $timeframe = 'hour')
{
    return proxmox_custom_apiRequest($hostname, $apiTokenID, $apiTokenSecret, 'GET', proxmox_custom_vmPath($node, $vmid) . '/rrddata', ['timeframe'=>$timeframe]);
}

function proxmox_custom_getVMResourceUsage($hostname, $apiTokenID, $apiTokenSecret, $node, $vmid)
{
    $status = proxmox_custom_apiRequest($hostname,$apiTokenID,$apiTokenSecret,'GET',proxmox_custom_vmPath($node,$vmid).'/status/current');
    return ['cpu'=>round(($status['cpu']??0)*100,2), 'mem'=>round(($status['mem']??0)/1048576,2),
        'maxmem'=>round(($status['maxmem']??0)/1048576,2), 'status'=>$status['status']??'unknown'];
}

function proxmox_custom_getPublicIP($serviceId)
{
    $hosting = Capsule::table('tblhosting')->where('id', $serviceId)->first(['dedicatedip']);
    if ($hosting && !empty($hosting->dedicatedip)) {
        return $hosting->dedicatedip;
    }

    $field = proxmox_custom_serviceField($serviceId, 'IP');
    if ($field) {
        $value = Capsule::table('tblcustomfieldsvalues')->where('fieldid', $field->id)->where('relid', $serviceId)->first();
        if ($value && !empty($value->value)) {
            return $value->value;
        }
    }
    return 'Unknown';
}

function proxmox_custom_ClientAreaAllowedFunctions()
{
    // The module template supplies POST forms with a session-bound nonce.
    return ['Start', 'Stop', 'Reboot', 'Console', 'Reinstall'];
}

function proxmox_custom_GoToPanel(array $params)
{
    return 'Direct Proxmox panel access is disabled. Open Console from your service page.';
}

function proxmox_custom_Reboot(array $params)
{
    return proxmox_custom_serviceAction($params, 'Reboot');
}

function proxmox_custom_rebootVM($hostname, $apiTokenID, $apiTokenSecret, $node, $vmid)
{
    $upid = proxmox_custom_apiRequest($hostname, $apiTokenID, $apiTokenSecret, 'POST', proxmox_custom_vmPath($node, $vmid) . '/status/reboot');
    return proxmox_custom_waitForTaskCompletion($hostname, $apiTokenID, $apiTokenSecret, $node, $upid);
}

function proxmox_custom_Console(array $params)
{
    try {
        $location = proxmox_custom_withLock('service:' . (int) $params['serviceid'], function () use ($params) {
            proxmox_custom_requireClientAction($params, true);
            proxmox_custom_assertVmOwnership($params);
            $origin = getenv('CONSOLE_PUBLIC_ORIGIN');
            if (!$origin) { throw new RuntimeException('Console gateway is not configured.'); }
            $origin = proxmox_custom_httpsOrigin($origin);
            $vmid = proxmox_custom_getVMID($params['serviceid']);
            $node = proxmox_custom_resolveVMNode($params['serverhostname'],$params['serverusername'],$params['serverpassword'],$vmid);
            if (!proxmox_custom_isVMRunning($params['serverhostname'],$params['serverusername'],$params['serverpassword'],$node,$vmid)) {
                throw new RuntimeException('Start the VM before opening its console.');
            }
            return $origin . '/#' . proxmox_custom_consoleGrant($params,$node,$vmid);
        });
        header('Cache-Control: no-store');
        header('Referrer-Policy: no-referrer');
        header('Location: '.$location, true, 303);
        exit;
    } catch (Throwable $e) { return 'Error: '.$e->getMessage(); }
}


function proxmox_custom_Reinstall(array $params)
{
    return proxmox_custom_serviceAction($params, 'Reinstall');
}

function proxmox_custom_getLastReinstallTime($serviceId)
{
    $field = proxmox_custom_serviceField($serviceId, 'Last Reinstall Time');
    if (!$field) {
        return null;
    }
    $value = Capsule::table('tblcustomfieldsvalues')->where('fieldid', $field->id)->where('relid', $serviceId)->first();
    if ($value && !empty($value->value)) {
        return (int)$value->value;
    }
    return null;
}

function proxmox_custom_setLastReinstallTime($serviceId, $timestamp)
{
    proxmox_custom_writeServiceField($serviceId, 'Last Reinstall Time', $timestamp);
}
/**
 * Resolve the current node of a VM from the cluster view.
 * Fails closed if the cluster cannot resolve the VM.
 */
function proxmox_custom_resolveVMNode($hostname, $apiTokenID, $apiTokenSecret, $vmid, $fallbackNode = null)
{
    foreach (proxmox_custom_apiRequest($hostname, $apiTokenID, $apiTokenSecret, 'GET', '/cluster/resources', ['type'=>'vm']) as $vm) {
        if (($vm['type'] ?? '') === 'qemu' && (int) ($vm['vmid'] ?? 0) === (int) $vmid && !empty($vm['node'])) {
            proxmox_custom_vmPath($vm['node'], $vmid);
            return $vm['node'];
        }
    }
    throw new RuntimeException('VM was not found in the cluster.');
}


function proxmox_custom_SuspendAccountLocked(array $params)
{
    $serviceId      = $params['serviceid'];
    $serverHostname = $params['serverhostname'];
    $apiTokenID     = $params['serverusername'];
    $apiTokenSecret = $params['serverpassword'];
    $nodeConfigured = $params['configoption2'];
    $roleid = 'PVEVMUser';

    $vmid = proxmox_custom_getVMID($serviceId);
    $node = proxmox_custom_resolveVMNode($serverHostname, $apiTokenID, $apiTokenSecret, $vmid, $nodeConfigured);

    $userId        = $params['userid'];
    $proxmoxUserID = 'client' . $userId . '@pve';

    try {
        // Idempotent so a queued retry can finish: stop only if needed.
        if (proxmox_custom_getVMStatus($serverHostname, $apiTokenID, $apiTokenSecret, $node, $vmid) !== 'stopped') {
            proxmox_custom_stopVM($serverHostname, $apiTokenID, $apiTokenSecret, $node, $vmid);
        }

        $path = "/vms/{$vmid}";
        if (proxmox_custom_userExists($serverHostname, $apiTokenID, $apiTokenSecret, $proxmoxUserID)) {
            proxmox_custom_removePermissions($serverHostname, $apiTokenID, $apiTokenSecret, $proxmoxUserID, $path, $roleid);
        }

        // Last step: until Suspend fully succeeds the service is still Active and keeps start at boot.
        proxmox_custom_setOnBoot($serverHostname, $apiTokenID, $apiTokenSecret, $node, $vmid, false);

        return 'success';
    } catch (Exception $e) {
        logModuleCall('proxmox_custom', __FUNCTION__, ['serviceid' => $serviceId], $e->getMessage(), null);
        return 'Error: ' . $e->getMessage();
    }
}


function proxmox_custom_UnsuspendAccountLocked(array $params)
{
    $serviceId      = $params['serviceid'];
    $serverHostname = $params['serverhostname'];
    $apiTokenID     = $params['serverusername'];
    $apiTokenSecret = $params['serverpassword'];
    $nodeConfigured = $params['configoption2'];

    $vmid = proxmox_custom_getVMID($serviceId);
    $node = proxmox_custom_resolveVMNode($serverHostname, $apiTokenID, $apiTokenSecret, $vmid, $nodeConfigured);

    $userId        = $params['userid'];
    $proxmoxUserID = 'client' . $userId . '@pve';

    try {
        $path   = "/vms/{$vmid}";
        $roleid = 'PVEVMUser';

        // Idempotent so a queued retry can finish: start only if needed, then boot with the node again.
        if (proxmox_custom_getVMStatus($serverHostname, $apiTokenID, $apiTokenSecret, $node, $vmid) !== 'running') {
            proxmox_custom_startVM($serverHostname, $apiTokenID, $apiTokenSecret, $node, $vmid);
        }
        proxmox_custom_setOnBoot($serverHostname, $apiTokenID, $apiTokenSecret, $node, $vmid, true);

        return 'success';
    } catch (Exception $e) {
        logModuleCall('proxmox_custom', __FUNCTION__, ['serviceid' => $serviceId], $e->getMessage(), null);
        return 'Error: ' . $e->getMessage();
    }
}


function proxmox_custom_TerminateAccountLocked(array $params)
{
    $serviceId      = $params['serviceid'];
    $serverHostname = $params['serverhostname'];
    $apiTokenID     = $params['serverusername'];
    $apiTokenSecret = $params['serverpassword'];
    $nodeConfigured = $params['configoption2'];
    $roleid         = 'PVEVMUser';

    $vmid = proxmox_custom_getVMID($serviceId);
    $node = proxmox_custom_resolveVMNode($serverHostname, $apiTokenID, $apiTokenSecret, $vmid, $nodeConfigured);

    $userId        = $params['userid'];
    $proxmoxUserID = 'client' . $userId . '@pve';

    try {
        $isRunning = proxmox_custom_isVMRunning($serverHostname, $apiTokenID, $apiTokenSecret, $node, $vmid);
        if ($isRunning) {
            // This function now waits for the task to complete
            proxmox_custom_stopVM($serverHostname, $apiTokenID, $apiTokenSecret, $node, $vmid);
            logModuleCall('proxmox_custom', __FUNCTION__, 'Stopped VM', ['vmid' => $vmid], null);
        }

        $userExists = proxmox_custom_userExists($serverHostname, $apiTokenID, $apiTokenSecret, $proxmoxUserID);
        logModuleCall('proxmox_custom', __FUNCTION__, 'Checked User Existence', ['proxmoxUserID' => $proxmoxUserID, 'userExists' => $userExists], null);
        if ($userExists) {
            $path = "/vms/{$vmid}";
            proxmox_custom_removePermissions($serverHostname, $apiTokenID, $apiTokenSecret, $proxmoxUserID, $path, $roleid);
            logModuleCall('proxmox_custom', __FUNCTION__, 'Removed Permissions', ['proxmoxUserID' => $proxmoxUserID, 'path' => $path, 'roleid' => $roleid], null);
        } else {
            logModuleCall('proxmox_custom', __FUNCTION__, 'User Does Not Exist, Skipping Remove Permissions', ['proxmoxUserID' => $proxmoxUserID], null);
        }

        // This function now waits for the task to complete
        proxmox_custom_destroyVM($serverHostname, $apiTokenID, $apiTokenSecret, $node, $vmid);
        logModuleCall('proxmox_custom', __FUNCTION__, 'Destroyed VM', ['vmid' => $vmid], null);

        if (empty($params['__reinstall'])) {
            proxmox_custom_ensureProvisioningTable();
            Capsule::table('mod_proxmox_provisioning')->where('service_id', $serviceId)->delete();
        }
        return 'success';
    } catch (Exception $e) {
        logModuleCall('proxmox_custom', __FUNCTION__, ['serviceid' => $serviceId], $e->getMessage(), null);
        return 'Error: ' . $e->getMessage();
    }
}


function proxmox_custom_getAvailableMACLocked($serverId, $hostname, $apiTokenID, $apiTokenSecret, $node, $preferredMac = '', $strictPreferredMac = false, $preferredIP = '', $serviceId = 0, $excludeVmid = 0)
{
    logModuleCall('proxmox_custom', __FUNCTION__, 'Fetching Assigned IP Addresses from server configuration', ['serverId' => $serverId], null);

    $serverDetails = Capsule::table('tblservers')->where('id', $serverId)->first();
    if (!$serverDetails) {
        throw new Exception('Server details not found.');
    }

    $assignedIPsRaw = $serverDetails->assignedips;
    if (empty($assignedIPsRaw)) {
        throw new Exception('No MAC addresses configured in the "Assigned IP Addresses" field.');
    }

    $preferredMac = strtolower(trim((string) $preferredMac));
    $preferredIP = trim((string) $preferredIP);

    $macPool = [];
    $lines = explode("\n", $assignedIPsRaw);
    foreach ($lines as $line) {
        $line = trim($line);
        if (empty($line)) {
            continue;
        }

        // Parse MAC=IP | MAC=IP;Bridge | MAC=IP;Bridge,MTU | MAC=IP;Bridge,MTU,PrivateIP
        //
        // El cuarto campo es la IP PRIVADA que el DHCP le tiene reservada a esa MAC.
        // Con eso el alta puede armar el ipset ipfilter-net0 y dejar el anti-spoofing
        // por IP aplicado sin depender de ningun reconciliador externo.
        if (strpos($line, '=') !== false) {
            list($mac, $configData) = explode('=', $line, 2);
            $mac = strtolower(trim($mac));
            $configData = trim($configData);

            // Set defaults
            $ip = $configData;
            $bridge = 'vmbr1';
            $mtu = null;
            $privateIP = null;

            if (strpos($configData, ';') !== false) {
                list($ip, $bridgeData) = explode(';', $configData, 2);
                $ip = trim($ip);
                $bridgeData = trim($bridgeData);

                if (strpos($bridgeData, ',') !== false) {
                    $partes = explode(',', $bridgeData, 3);
                    $bridge = trim($partes[0]);
                    $mtu    = trim($partes[1]) === '' ? null : (ctype_digit(trim($partes[1])) ? (int) trim($partes[1]) : -1);

                    // Se valida aca: un typo en el pool que llegue al ipset deja al
                    // VPS sin red. Si no es una IP valida, se ignora y queda sin ipfilter.
                    if (isset($partes[2]) && trim($partes[2]) !== '') {
                        $privateIP = trim($partes[2]);
                    }
                } else {
                    $bridge = $bridgeData;
                }
            }

            $macPool[$mac] = [
                'ip'        => $ip,
                'bridge'    => $bridge,
                'mtu'       => $mtu,
                'privateIP' => $privateIP,
            ];
        } else {
            $macPool[$line] = [
                'ip'        => '',
                'bridge'    => 'vmbr1',
                'mtu'       => null,
                'privateIP' => null,
            ];
        }
    }

    foreach ($macPool as $mac => $entry) {
        proxmox_custom_validateNetwork([$mac, $entry['ip'], $entry['bridge'], $entry['mtu'], $entry['privateIP']]);
    }

    if (empty($macPool)) {
        throw new Exception('MAC Address Pool is empty or invalid.');
    }
    logModuleCall('proxmox_custom', __FUNCTION__, 'Parsed MAC-IP Pool', ['macPool' => $macPool], null);

    // Cluster-wide MAC usage check to avoid duplicates on different nodes.
    $usedMacs = proxmox_custom_getUsedMACs($hostname, $apiTokenID, $apiTokenSecret, $node, $excludeVmid);
    $usedMacLookup = array_flip(array_map('strtolower', $usedMacs));
    $usedIPs = proxmox_custom_getUsedServiceIPs((int) $serviceId);
    $usedIPLookup = array_flip($usedIPs);
    foreach (Capsule::table('mod_proxmox_provisioning')->where('service_id', '!=', (int) $serviceId)->get() as $reservation) {
        $reserved = json_decode($reservation->network ?? '', true);
        if (is_array($reserved)) {
            $usedMacLookup[strtolower($reserved[0])] = true;
            $usedIPLookup[strtolower($reserved[1])] = true;
        }
    }

    logModuleCall('proxmox_custom', __FUNCTION__, 'Retrieved Used MAC Addresses', ['usedMacs' => $usedMacs], null);
    logModuleCall('proxmox_custom', __FUNCTION__, 'Retrieved Used Service IPs', ['usedIPs' => $usedIPs], null);

    if ($preferredMac !== '') {
        $preferredPoolMac = '';
        foreach (array_keys($macPool) as $poolMac) {
            if (strtolower($poolMac) === $preferredMac) {
                $preferredPoolMac = $poolMac;
                break;
            }
        }

        if ($preferredPoolMac !== '') {
            if (!isset($usedMacLookup[$preferredMac])) {
                $details = $macPool[$preferredPoolMac];
                if (empty($details['ip']) && $preferredIP !== '') {
                    $details['ip'] = $preferredIP;
                }
                if ($strictPreferredMac && $preferredIP !== '' && $details['ip'] !== $preferredIP) { throw new Exception('Preferred IP differs from the configured MAC pool; refusing to change identity.'); }
                $candidateIP = strtolower(trim((string) $details['ip']));
                if ($candidateIP !== '' && isset($usedIPLookup[$candidateIP])) {
                    if ($strictPreferredMac) {
                        throw new Exception("Preferred IP {$details['ip']} is already assigned to another service.");
                    }
                } else {
                    if (!empty($serviceId) && $candidateIP !== '') {
                        proxmox_custom_reserveNetwork($serviceId, [$preferredPoolMac, $details['ip'], $details['bridge'], $details['mtu'], $details['privateIP']]);
                    }

                    logModuleCall('proxmox_custom', __FUNCTION__, 'Using preferred MAC address', [
                        'macAddress' => $preferredPoolMac,
                        'publicIP' => $details['ip'],
                        'bridge' => $details['bridge'],
                        'mtu' => $details['mtu'],
                        'privateIP' => $details['privateIP'],
                    ], null);

                    return [$preferredPoolMac, $details['ip'], $details['bridge'], $details['mtu'], $details['privateIP']];
                }
            }

            if ($strictPreferredMac) {
                throw new Exception("Preferred MAC {$preferredPoolMac} is already in use on the cluster.");
            }
        } elseif ($strictPreferredMac) {
            throw new Exception("Preferred MAC {$preferredMac} is not present in the assigned MAC pool.");
        }
    }

    foreach ($macPool as $mac => $details) {
        if (!isset($usedMacLookup[strtolower($mac)])) {
            $candidateIP = strtolower(trim((string) $details['ip']));
            if ($candidateIP !== '' && isset($usedIPLookup[$candidateIP])) {
                continue;
            }

            if (!empty($serviceId) && $candidateIP !== '') {
                proxmox_custom_reserveNetwork($serviceId, [$mac, $details['ip'], $details['bridge'], $details['mtu'], $details['privateIP']]);
            }

            logModuleCall('proxmox_custom', __FUNCTION__, 'Found available MAC address', [
                'macAddress' => $mac,
                'publicIP' => $details['ip'],
                'bridge' => $details['bridge'],
                'mtu' => $details['mtu'],
                'privateIP' => $details['privateIP'],
            ], null);

            return [$mac, $details['ip'], $details['bridge'], $details['mtu'], $details['privateIP']];
        }
    }

    throw new Exception('No available MAC addresses in the pool.');
}


function proxmox_custom_StartLocked(array $params)
{
    try {
        $serverHostname = $params['serverhostname'];
        $apiTokenID     = $params['serverusername'];
        $apiTokenSecret = $params['serverpassword'];
        $nodeConfigured = $params['configoption2'];
        $serviceId      = $params['serviceid'];
        $vmid = proxmox_custom_getVMID($serviceId);
        $node = proxmox_custom_resolveVMNode($serverHostname, $apiTokenID, $apiTokenSecret, $vmid, $nodeConfigured);
        proxmox_custom_startVM($serverHostname, $apiTokenID, $apiTokenSecret, $node, $vmid);
        return 'success';
    } catch (Exception $e) {
        return 'Error: ' . $e->getMessage();
    }
}


function proxmox_custom_StopLocked(array $params)
{
    try {
        $serverHostname = $params['serverhostname'];
        $apiTokenID     = $params['serverusername'];
        $apiTokenSecret = $params['serverpassword'];
        $nodeConfigured = $params['configoption2'];
        $serviceId      = $params['serviceid'];
        $vmid = proxmox_custom_getVMID($serviceId);
        $node = proxmox_custom_resolveVMNode($serverHostname, $apiTokenID, $apiTokenSecret, $vmid, $nodeConfigured);
        proxmox_custom_stopVM($serverHostname, $apiTokenID, $apiTokenSecret, $node, $vmid);
        return 'success';
    } catch (Exception $e) {
        return 'Error: ' . $e->getMessage();
    }
}


function proxmox_custom_RebootLocked(array $params)
{
    try {
        $serverHostname = $params['serverhostname'];
        $apiTokenID     = $params['serverusername'];
        $apiTokenSecret = $params['serverpassword'];
        $nodeConfigured = $params['configoption2'];
        $serviceId      = $params['serviceid'];
        $vmid = proxmox_custom_getVMID($serviceId);
        $node = proxmox_custom_resolveVMNode($serverHostname, $apiTokenID, $apiTokenSecret, $vmid, $nodeConfigured);
        proxmox_custom_rebootVM($serverHostname, $apiTokenID, $apiTokenSecret, $node, $vmid);
        return 'success';
    } catch (Exception $e) {
        return 'Error: ' . $e->getMessage();
    }
}


function proxmox_custom_ReinstallLocked(array $params)
{
    try {
        $serviceId = $params['serviceid'];
        $currentTime = time();
        $lastReinstallTime = proxmox_custom_getLastReinstallTime($serviceId);

        if ($lastReinstallTime && ($currentTime - $lastReinstallTime) < 1800) {
            $remainingTime = 1800 - ($currentTime - $lastReinstallTime);
            $minutes = ceil($remainingTime / 60);
            throw new Exception("You must wait {$minutes} more minute(s) before you can reinstall the server.");
        }

        // Snapshot current MAC/IP so reinstall can preserve network identity.
        $serverHostname = $params['serverhostname'];
        $apiTokenID     = $params['serverusername'];
        $apiTokenSecret = $params['serverpassword'];
        $nodeConfigured = $params['configoption2'];
        $vmid           = proxmox_custom_getVMID($serviceId);
        $resolvedNode   = proxmox_custom_resolveVMNode($serverHostname, $apiTokenID, $apiTokenSecret, $vmid, $nodeConfigured);

        $vmConfig = proxmox_custom_getVMConfig($serverHostname, $apiTokenID, $apiTokenSecret, $resolvedNode, $vmid);
        $preferredMac = proxmox_custom_extractPrimaryMAC($vmConfig);
        if (empty($preferredMac)) {
            throw new Exception('Unable to detect the current VM MAC address. Reinstall aborted to avoid changing IP assignment.');
        }

        $preferredIP = proxmox_custom_getPublicIP($serviceId);
        if ($preferredIP === 'Unknown') {
            $preferredIP = '';
        }

        logModuleCall('proxmox_custom', __FUNCTION__, 'Captured current network identity for reinstall', ['serviceId' => $serviceId, 'preferredMac' => $preferredMac, 'preferredIP' => $preferredIP], null);

        proxmox_custom_ensureProvisioningTable();
        $resources = proxmox_custom_validateResources($params);
        $existingAttempt = Capsule::table('mod_proxmox_provisioning')->where('service_id', $serviceId)->first();
        if ($existingAttempt && !in_array($existingAttempt->stage, ['complete', 'reinstall-pending'], true)) {
            throw new Exception('An incomplete provisioning attempt requires recovery before another reinstall.');
        }
        // Save reservation metadata before deletion, under the same service lock.
        Capsule::table('mod_proxmox_provisioning')->updateOrInsert(['service_id' => $serviceId], [
            'server_id' => (int) $params['serverid'], 'vmid' => (int) $vmid, 'template_id' => $resources['template'],
            'marker' => 'whmcs:' . $serviceId . ':' . bin2hex(random_bytes(24)), 'stage' => 'reinstall-pending',
            'previous_description' => $vmConfig['description'] ?? '', 'network' => null,
        ]);
        try {
            proxmox_custom_preflight($params, $preferredMac, $preferredIP, $vmid);
        } catch (Throwable $e) {
            // No destructive API was called: restore the prior recovery metadata.
            if ($existingAttempt) { Capsule::table('mod_proxmox_provisioning')->where('service_id', $serviceId)->update((array) $existingAttempt); }
            else { Capsule::table('mod_proxmox_provisioning')->where('service_id', $serviceId)->delete(); }
            throw $e;
        }
        proxmox_custom_setLastReinstallTime($serviceId, $currentTime);
        $params['__reinstall'] = true;
        $terminateResult = proxmox_custom_TerminateAccountLocked($params);
        if ($terminateResult !== 'success') {
            throw new Exception('Failed to terminate the existing VM: ' . $terminateResult);
        }
        Capsule::table('mod_proxmox_provisioning')->where('service_id', $serviceId)->update(['stage' => 'reserved', 'previous_description' => null]);

        $createParams = $params;
        $createParams['__preferredMac'] = $preferredMac;
        $createParams['__preferredIP'] = $preferredIP;
        $createParams['__strictPreferredMac'] = true;

        $createResult = proxmox_custom_CreateAccountLocked($createParams);
        if ($createResult !== 'success') {
            throw new Exception('Failed to create the new VM: ' . $createResult);
        }

        proxmox_custom_setLastReinstallTime($serviceId, $currentTime);
        return 'success';

    } catch (Exception $e) {
        logModuleCall('proxmox_custom', __FUNCTION__, ['serviceid' => $serviceId], $e->getMessage(), null);
        return 'Error: ' . $e->getMessage();
    }
}


function proxmox_custom_serviceField($serviceId, $name)
{
    $service = Capsule::table('tblhosting')->where('id', (int) $serviceId)->first();
    if (!$service) { throw new RuntimeException('Service does not exist.'); }
    foreach ([(int) $service->packageid, 0] as $productId) {
        $fields = Capsule::table('tblcustomfields')->where('type', 'product')->where('relid', $productId)->where('fieldname', $name)->get();
        if (count($fields) > 1) { throw new RuntimeException('Duplicate module custom fields require administrator review.'); }
        if (count($fields) === 1) { return $fields[0]; }
    }
    return null;
}


function proxmox_custom_writeServiceField($serviceId, $name, $value)
{
    $service = Capsule::table('tblhosting')->where('id', (int) $serviceId)->first();
    if (!$service) { throw new RuntimeException('Service does not exist.'); }
    // Field definitions are shared by services. Serialize creation across service locks.
    proxmox_custom_withLock('custom-field:' . $name, function () use ($serviceId, $service, $name, $value) {
        $field = proxmox_custom_serviceField($serviceId, $name);
        if ($field && !(int) $field->adminonly) { throw new RuntimeException($name . ' must be an administrator-only custom field.'); }
        if ($field) { $fieldId = $field->id; }
        else {
            $fieldId = Capsule::table('tblcustomfields')->insertGetId(['type' => 'product', 'relid' => (int) $service->packageid,
                'fieldname' => $name, 'fieldtype' => 'text', 'description' => 'Managed by Proxmox module',
                'required' => '0', 'showorder' => '0', 'showinvoice' => '0', 'adminonly' => '1']);
        }
        Capsule::table('tblcustomfieldsvalues')->updateOrInsert(['fieldid' => $fieldId, 'relid' => (int) $serviceId], ['value' => $value]);
    });
}
}
