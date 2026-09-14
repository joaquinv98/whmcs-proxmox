<?php
// Offline: run php -n tests/state_test.php. Execute actual source functions with in-memory DB/API boundaries.
namespace WHMCS\Database {
    class Capsule {
        public static $tables = [];
        static function table($name) { return new \StateQuery($name); }
        static function schema() { return new class { function hasTable($name) { return $GLOBALS['schemaPresent']; } }; }
        static function connection() { return new class { function getPdo() { return new \StatePdo; } }; }
    }
}
namespace {
use WHMCS\Database\Capsule;
class StateQuery {
    private $name; private $filters = [];
    function __construct($name) { $this->name = $name; }
    function where($key, $value) { $this->filters[$key] = $value; return $this; }
    private function matches($row) { foreach ($this->filters as $key => $value) { if (($row[$key] ?? null) != $value) return false; } return true; }
    function get() { return array_map(fn($row) => (object) $row, array_values(array_filter(Capsule::$tables[$this->name] ?? [], fn($row) => $this->matches($row)))); }
    function first() { return $this->get()[0] ?? null; }
    function insertGetId($row) {
        $ids = array_column(Capsule::$tables[$this->name] ?? [], 'id');
        $row['id'] = $ids ? max($ids) + 1 : 1;
        Capsule::$tables[$this->name][] = $row;
        return $row['id'];
    }
    function updateOrInsert($where, $values) {
        foreach (Capsule::$tables[$this->name] as &$row) {
            $matches = true;
            foreach ($where as $key => $value) if (($row[$key] ?? null) != $value) $matches = false;
            if ($matches) { $row = array_merge($row, $values); return; }
        }
        unset($row);
        Capsule::$tables[$this->name][] = array_merge($where, $values);
    }
}
class StatePdo { function prepare($sql) { return new StateStatement($sql); } }
class StateStatement {
    private $sql; private $result;
    function __construct($sql) { $this->sql = $sql; }
    function execute($args) {
        $key = $args[0];
        if (str_contains($this->sql, 'GET_LOCK')) {
            $this->result = empty($GLOBALS['held'][$key]) ? 1 : 0;
            if ($this->result) {
                $GLOBALS['held'][$key] = true;
                $GLOBALS['events'][] = 'lock';
                $GLOBALS['lockNames'][] = $key;
                if ($GLOBALS['yieldNextLock']) { $GLOBALS['yieldNextLock'] = false; \Fiber::suspend(); }
            }
        } else {
            unset($GLOBALS['held'][$key]); $this->result = 1; $GLOBALS['events'][] = 'unlock';
        }
    }
    function fetchColumn() { return $this->result; }
}
function loadStateFunctions($file, array $wanted) {
    $tokens = token_get_all(file_get_contents($file)); $loaded = [];
    for ($i = 0; $i < count($tokens); $i++) {
        if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_FUNCTION) continue;
        $name = '';
        for ($j = $i + 1; $j < count($tokens); $j++) {
            if (is_array($tokens[$j]) && $tokens[$j][0] === T_STRING) { $name = $tokens[$j][1]; break; }
            if ($tokens[$j] === '(') break;
        }
        if (!in_array($name, $wanted, true)) continue;
        $code = ''; $depth = 0; $body = false;
        for (; $i < count($tokens); $i++) {
            $token = $tokens[$i]; $code .= is_array($token) ? $token[1] : $token;
            if ($token === '{' || (is_array($token) && in_array($token[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) { $depth++; $body = true; }
            if ($token === '}' && --$depth === 0 && $body) break;
        }
        eval('use WHMCS\\Database\\Capsule; ' . $code);
        $loaded[] = $name;
    }
    if (array_diff($wanted, $loaded)) throw new RuntimeException('Requested production function not found');
}
loadStateFunctions(__DIR__ . '/../proxmox_custom.php', ['proxmox_custom_getVMID', 'proxmox_custom_serviceField', 'proxmox_custom_writeServiceField', 'proxmox_custom_Console']);
loadStateFunctions(__DIR__ . '/../access.php', ['proxmox_custom_assertVmOwnership', 'proxmox_custom_validateServiceFields']);
loadStateFunctions(__DIR__ . '/../lifecycle.php', ['proxmox_custom_withLock', 'proxmox_custom_ensureProvisioningTable', 'proxmox_custom_serviceAction']);

function proxmox_custom_resolveVMNode($host, $id, $secret, $vmid) { $GLOBALS['events'][] = 'resolve:' . $vmid; return 'node1'; }
function proxmox_custom_getVMConfig($host, $id, $secret, $node, $vmid) { $GLOBALS['events'][] = 'ownership-read:' . $vmid; return ['description' => $GLOBALS['vmMarker']]; }
function proxmox_custom_requireClientAction($params, $console = false) {
    $GLOBALS['events'][] = $console ? 'auth-console' : 'auth-action';
    $GLOBALS['authInsideLock'] = !empty($GLOBALS['held']);
    if ($GLOBALS['failAuth']) throw new RuntimeException('authorization rejected');
}
function proxmox_custom_revokeConsoleSessions($params) {
    $GLOBALS['events'][] = 'revoke';
    $GLOBALS['revocations'][] = ['serviceid' => $params['serviceid'], 'serverid' => $params['serverid'], 'locked' => !empty($GLOBALS['held'])];
    if ($GLOBALS['failRevoke']) throw new RuntimeException('revocation failed');
}
function proxmox_custom_httpsOrigin($origin) { return $origin; }
function proxmox_custom_isVMRunning(...$args) { $GLOBALS['events'][] = 'running-check'; return $GLOBALS['running']; }
function proxmox_custom_consoleGrant($params, $node, $vmid) {
    $GLOBALS['events'][] = 'issue:' . $vmid;
    $GLOBALS['issuerInsideLock'] = !empty($GLOBALS['held']);
    // Stop before the actual Console function's HTTP redirect/exit; all authorization/issuance flow ran.
    throw new RuntimeException('ISSUER_TEST_SENTINEL');
}
function stateMutation($action) { $GLOBALS['events'][] = 'mutate:' . $action; return 'success'; }
function proxmox_custom_StartLocked($params) { return stateMutation('Start'); }
function proxmox_custom_StopLocked($params) { return stateMutation('Stop'); }
function proxmox_custom_RebootLocked($params) { return stateMutation('Reboot'); }
function proxmox_custom_ReinstallLocked($params) { return stateMutation('Reinstall'); }
function proxmox_custom_SuspendAccountLocked($params) { return stateMutation('SuspendAccount'); }
function proxmox_custom_TerminateAccountLocked($params) { return stateMutation('TerminateAccount'); }
function proxmox_custom_UnsuspendAccountLocked($params) { return stateMutation('UnsuspendAccount'); }
function proxmox_custom_CreateAccountLocked($params) { return stateMutation('CreateAccount'); }
$checks = 0; $failures = [];
function check($ok, $name) { global $checks, $failures; $checks++; echo ($ok ? 'PASS ' : 'FAIL ') . $name . "\n"; if (!$ok) $failures[] = $name; }
function fails($operation, $name) { try { $operation(); check(false, $name); } catch (Throwable $e) { check(true, $name); } }
function resetState($durable = false) {
    Capsule::$tables = ['tblhosting' => [['id' => 101, 'packageid' => 57, 'server' => 1], ['id' => 102, 'packageid' => 57, 'server' => 1], ['id' => 103, 'packageid' => 58, 'server' => 1]],
        'tblproducts' => [['id' => 57, 'servertype' => 'proxmox_custom'], ['id' => 58, 'servertype' => 'other']],
        'tblcustomfields' => [
            ['id' => 1, 'type' => 'product', 'relid' => 0, 'fieldname' => 'VMID', 'adminonly' => 1],
            ['id' => 2, 'type' => 'product', 'relid' => 57, 'fieldname' => 'VMID', 'adminonly' => 1],
            ['id' => 3, 'type' => 'product', 'relid' => 58, 'fieldname' => 'VMID', 'adminonly' => 1]],
        'tblcustomfieldsvalues' => [['fieldid' => 1, 'relid' => 101, 'value' => '999'], ['fieldid' => 2, 'relid' => 101, 'value' => '201'], ['fieldid' => 3, 'relid' => 103, 'value' => '301']],
        'mod_proxmox_provisioning' => $durable ? [['service_id' => 101, 'server_id' => 1, 'vmid' => 401, 'marker' => 'owned-marker', 'stage' => 'complete']] : []];
    foreach (['held', 'events', 'lockNames', 'revocations', 'proxmox_custom_edited_service'] as $key) $GLOBALS[$key] = [];
    foreach (['yieldNextLock', 'failAuth', 'failRevoke', 'issuerInsideLock', 'authInsideLock'] as $key) $GLOBALS[$key] = false;
    $GLOBALS['schemaPresent'] = true; $GLOBALS['running'] = true; $GLOBALS['vmMarker'] = 'owned-marker';
}
function stateParams() { return ['serviceid' => 101, 'serverid' => 1, 'serverhostname' => 'fixed.example', 'serverusername' => 'fake', 'serverpassword' => 'fake']; }
function noMutation() { return !array_filter($GLOBALS['events'], fn($event) => str_starts_with($event, 'mutate:')); }

resetState();
$before = Capsule::$tables;
proxmox_custom_validateServiceFields(101);
check(Capsule::$tables === $before && $GLOBALS['events'] === [], 'managed-field preflight accepts valid/missing fields without writes or upstream calls');
resetState(); Capsule::$tables['tblcustomfields'] = [];
$before = Capsule::$tables;
proxmox_custom_validateServiceFields(101);
check(Capsule::$tables === $before && $GLOBALS['events'] === [], 'managed-field preflight permits first provisioning without creating missing definitions');
fails(fn() => proxmox_custom_validateServiceFields(999), 'managed-field preflight rejects missing service');
foreach (['VMID', 'IP', 'Last Reinstall Time'] as $name) {
    resetState(true);
    Capsule::$tables['tblcustomfields'] = [['id' => 9, 'type' => 'product', 'relid' => 57, 'fieldname' => $name, 'adminonly' => 0]];
    $before = Capsule::$tables;
    fails(fn() => proxmox_custom_validateServiceFields(101), 'preflight rejects client-editable ' . $name . ' even with durable VM ownership');
    check(Capsule::$tables === $before && $GLOBALS['events'] === [], $name . ' unsafe metadata rejection has no writes or upstream calls');
    Capsule::$tables['tblcustomfields'][0]['adminonly'] = 1;
    Capsule::$tables['tblcustomfields'][] = Capsule::$tables['tblcustomfields'][0];
    $before = Capsule::$tables;
    fails(fn() => proxmox_custom_validateServiceFields(101), 'preflight rejects duplicate product ' . $name . ' definitions');
    check(Capsule::$tables === $before && $GLOBALS['events'] === [], $name . ' duplicate rejection has no writes or upstream calls');
    foreach (Capsule::$tables['tblcustomfields'] as &$field) $field['relid'] = 0;
    unset($field);
    fails(fn() => proxmox_custom_validateServiceFields(101), 'preflight rejects ambiguous global fallback for ' . $name);
}

resetState();
check(proxmox_custom_serviceField(101, 'VMID')->id === 2, 'product field takes priority over legacy global field');
check(proxmox_custom_serviceField(103, 'VMID')->id === 3, 'different product resolves its own field');
check(proxmox_custom_getVMID(101) === 201, 'legacy VMID reads product-scoped service value');
Capsule::$tables['tblcustomfields'] = array_values(array_filter(Capsule::$tables['tblcustomfields'], fn($field) => $field['id'] !== 2));
check(proxmox_custom_getVMID(101) === 999, 'global fallback only used when product field absent');
resetState(); Capsule::$tables['tblcustomfields'][] = Capsule::$tables['tblcustomfields'][1];
fails(fn() => proxmox_custom_serviceField(101, 'VMID'), 'duplicate product field definitions fail closed');
resetState(); Capsule::$tables['tblcustomfields'] = [Capsule::$tables['tblcustomfields'][0], Capsule::$tables['tblcustomfields'][0]];
fails(fn() => proxmox_custom_serviceField(101, 'VMID'), 'duplicate global field definitions fail closed');
resetState(); Capsule::$tables['tblcustomfields'][1]['adminonly'] = 0;
fails(fn() => proxmox_custom_getVMID(101), 'client-editable product VMID rejected despite safe global field');
fails(fn() => proxmox_custom_writeServiceField(101, 'VMID', 601), 'write refuses existing client-editable managed field');
check(Capsule::$tables['tblcustomfieldsvalues'][1]['value'] === '201', 'rejected managed field write has no side effect');
resetState(); Capsule::$tables['tblcustomfields'] = [];
fails(fn() => proxmox_custom_getVMID(101), 'missing VMID field rejected');
fails(fn() => proxmox_custom_serviceField(999, 'VMID'), 'missing service rejected');
resetState(true); Capsule::$tables['tblcustomfields'][1]['adminonly'] = 0;
check(proxmox_custom_getVMID(101) === 401, 'durable VMID overrides legacy custom-field value and unsafe old definition');
foreach (['', '../999', '1e3', '100.0', ' 100', '-100', 99, 1000000000, '99999999999999999999'] as $invalid) {
    resetState(true); Capsule::$tables['mod_proxmox_provisioning'][0]['vmid'] = $invalid;
    fails(fn() => proxmox_custom_getVMID(101), 'durable malformed VMID rejected: ' . json_encode($invalid));
    resetState(); Capsule::$tables['tblcustomfieldsvalues'][1]['value'] = $invalid;
    fails(fn() => proxmox_custom_getVMID(101), 'legacy malformed VMID rejected: ' . json_encode($invalid));
}
resetState(true); $GLOBALS['schemaPresent'] = false;
fails(fn() => proxmox_custom_getVMID(101), 'missing durable schema blocks fallback');
resetState(true); Capsule::$tables['mod_proxmox_provisioning'][0]['server_id'] = 2;
fails(fn() => proxmox_custom_assertVmOwnership(stateParams()), 'changed durable server rejected');
check($GLOBALS['events'] === [], 'changed server rejected before any upstream lookup');
resetState(true); $GLOBALS['vmMarker'] = 'foreign-marker';
fails(fn() => proxmox_custom_assertVmOwnership(stateParams()), 'different VM marker rejected');
check($GLOBALS['events'] === ['resolve:401', 'ownership-read:401'], 'ownership checks the durable VMID instead of legacy VMID');
resetState(true);
Capsule::$tables['mod_proxmox_provisioning'][0]['stage'] = 'reinstall-pending';
Capsule::$tables['mod_proxmox_provisioning'][0]['marker'] = 'replacement-marker';
Capsule::$tables['mod_proxmox_provisioning'][0]['previous_description'] = 'owned-marker';
proxmox_custom_assertVmOwnership(stateParams());
check(true, 'pending reinstall still verifies original VM using saved previous description');
check(proxmox_custom_serviceAction(stateParams(), 'TerminateAccount') === 'success', 'failed-delete pending reinstall retains authorized explicit termination path');
check(proxmox_custom_serviceAction(stateParams(), 'Reinstall') === 'success', 'pending reinstall retains authorized explicit reinstall path');
check(str_contains(proxmox_custom_serviceAction(stateParams(), 'Start'), 'incomplete'), 'pending reinstall cannot be started as completed provisioning');
$GLOBALS['vmMarker'] = 'replacement-marker';
fails(fn() => proxmox_custom_assertVmOwnership(stateParams()), 'pending reinstall does not mistake replacement marker for original VM');
Capsule::$tables['mod_proxmox_provisioning'][0]['stage'] = 'reserved';
Capsule::$tables['mod_proxmox_provisioning'][0]['previous_description'] = null;
proxmox_custom_assertVmOwnership(stateParams());
check(true, 'after confirmed deletion transition ownership uses replacement marker');
$GLOBALS['vmMarker'] = 'owned-marker';
fails(fn() => proxmox_custom_assertVmOwnership(stateParams()), 'after deletion transition old VM marker no longer accepted');
Capsule::$tables['mod_proxmox_provisioning'][0]['stage'] = 'reinstall-pending';
fails(fn() => proxmox_custom_assertVmOwnership(stateParams()), 'pending reinstall without saved original description fails closed');

resetState(); Capsule::$tables['tblcustomfields'] = []; Capsule::$tables['tblcustomfieldsvalues'] = [];
$GLOBALS['yieldNextLock'] = true;
$first = new \Fiber(fn() => proxmox_custom_writeServiceField(101, 'VMID', 501));
$first->start();
fails(fn() => proxmox_custom_writeServiceField(102, 'VMID', 502), 'concurrent second service cannot create definition while shared field lock held');
$first->resume();
proxmox_custom_writeServiceField(102, 'VMID', 502);
proxmox_custom_writeServiceField(101, 'VMID', 503);
check(count(Capsule::$tables['tblcustomfields']) === 1, 'one managed field definition across two services and repeated writes');
check(count(Capsule::$tables['tblcustomfieldsvalues']) === 2, 'one field value per service, updates do not duplicate');
check(proxmox_custom_getVMID(101) === 503 && proxmox_custom_getVMID(102) === 502, 'shared definition keeps independent service values');
check(Capsule::$tables['tblcustomfields'][0]['adminonly'] === '1' && Capsule::$tables['tblcustomfields'][0]['relid'] === 57, 'new managed field is administrator-only and product-scoped');
check(count(array_unique($GLOBALS['lockNames'])) === 1 && empty($GLOBALS['held']), 'all field writers use same lock and release it');

foreach (['Start', 'Stop', 'Reboot', 'Reinstall', 'SuspendAccount', 'TerminateAccount', 'UnsuspendAccount'] as $action) {
    resetState(true); $GLOBALS['vmMarker'] = 'foreign-marker';
    check(str_starts_with(proxmox_custom_serviceAction(stateParams(), $action), 'Error: '), $action . ' rejects changed VM ownership');
    check(noMutation() && !in_array('revoke', $GLOBALS['events'], true) && empty($GLOBALS['held']), $action . ' ownership failure precedes revoke/mutation and releases lock');
}
foreach (['Start', 'Stop', 'Reboot', 'Reinstall'] as $action) {
    resetState(true); $GLOBALS['failAuth'] = true;
    check(str_contains(proxmox_custom_serviceAction(stateParams(), $action), 'authorization rejected'), $action . ' invokes authorization guard');
    check($GLOBALS['events'] === ['lock', 'auth-action', 'unlock'], $action . ' authorization failure precedes all upstream calls');
}
foreach (['SuspendAccount', 'TerminateAccount', 'Reinstall'] as $action) {
    resetState(true);
    check(proxmox_custom_serviceAction(stateParams(), $action) === 'success', $action . ' succeeds with valid ownership');
    check(array_search('ownership-read:401', $GLOBALS['events'], true) < array_search('revoke', $GLOBALS['events'], true)
        && array_search('revoke', $GLOBALS['events'], true) < array_search('mutate:' . $action, $GLOBALS['events'], true), $action . ' verifies ownership then revokes before mutation');
    resetState(true); $GLOBALS['failRevoke'] = true;
    check(str_contains(proxmox_custom_serviceAction(stateParams(), $action), 'revocation failed') && noMutation() && empty($GLOBALS['held']), $action . ' failed revocation blocks mutation and releases lock');
}
foreach (['Start', 'Reboot', 'UnsuspendAccount'] as $action) {
    resetState(true); Capsule::$tables['mod_proxmox_provisioning'][0]['stage'] = 'configuring';
    check(str_contains(proxmox_custom_serviceAction(stateParams(), $action), 'incomplete') && noMutation(), $action . ' cannot start partially provisioned VM');
}
resetState(true); $GLOBALS['vmMarker'] = 'foreign-marker';
check(proxmox_custom_serviceAction(stateParams(), 'CreateAccount') === 'success', 'CreateAccount delegates ownership/recovery to its dedicated creation implementation');
check($GLOBALS['events'] === ['lock', 'mutate:CreateAccount', 'unlock'], 'CreateAccount does not prematurely apply existing-VM ownership guard');

putenv('CONSOLE_PUBLIC_ORIGIN=https://console.example.test');
resetState(true);
check(proxmox_custom_Console(stateParams()) === 'Error: ISSUER_TEST_SENTINEL', 'actual Console path reaches scoped grant issuer');
check($GLOBALS['authInsideLock'] && $GLOBALS['issuerInsideLock'] && empty($GLOBALS['held']), 'Console lock encloses authorization and grant issuance and releases on exception');
check($GLOBALS['events'] === ['lock', 'auth-console', 'resolve:401', 'ownership-read:401', 'resolve:401', 'running-check', 'issue:401', 'unlock'], 'Console authenticates, verifies durable ownership, checks running state and signs exact VM');
resetState(true); $GLOBALS['failAuth'] = true;
check(str_contains(proxmox_custom_Console(stateParams()), 'authorization rejected') && !in_array('issue:401', $GLOBALS['events'], true), 'unauthorized Console never issues grant');
resetState(true); $GLOBALS['vmMarker'] = 'foreign-marker';
check(str_contains(proxmox_custom_Console(stateParams()), 'marker mismatch') && !in_array('issue:401', $GLOBALS['events'], true), 'foreign VM Console never issues grant');
resetState(true); $GLOBALS['running'] = false;
check(str_contains(proxmox_custom_Console(stateParams()), 'Start the VM') && !in_array('issue:401', $GLOBALS['events'], true), 'stopped VM Console never issues grant');

// Execute the actual pre/post service-edit hook registrations without loading unrelated WHMCS bootstrap.
function add_hook($name, $priority, $callback) { $GLOBALS['stateHooks'][$name] = $callback; }
$tokens = token_get_all(file_get_contents(__DIR__ . '/../hooks.php'));
for ($i = 0; $i < count($tokens); $i++) {
    if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_STRING || $tokens[$i][1] !== 'add_hook') continue;
    $code = ''; $parentheses = 0;
    for (; $i < count($tokens); $i++) {
        $token = $tokens[$i]; $code .= is_array($token) ? $token[1] : $token;
        if ($token === '(') $parentheses++;
        if ($token === ')') $parentheses--;
        if ($token === ';' && $parentheses === 0) break;
    }
    if (preg_match('/^add_hook\(\s*\x27(?:PreServiceEdit|ServiceEdit)\x27/', $code)) eval('use WHMCS\\Database\\Capsule; ' . $code);
}
check(isset($GLOBALS['stateHooks']['PreServiceEdit'], $GLOBALS['stateHooks']['ServiceEdit']), 'both actual service-edit lifecycle hooks loaded');
resetState(true);
$GLOBALS['stateHooks']['PreServiceEdit'](['serviceid' => 101]);
proxmox_custom_Console(stateParams()); // grant minted in the pre-save/DB-save gap
Capsule::$tables['tblhosting'][0]['server'] = 2;
$GLOBALS['stateHooks']['ServiceEdit'](['serviceid' => 101]);
check($GLOBALS['revocations'] === [['serviceid' => 101, 'serverid' => 1, 'locked' => true], ['serviceid' => 101, 'serverid' => 1, 'locked' => true]], 'post-edit revokes captured old server tuple, not changed new server');
$issue = array_search('issue:401', $GLOBALS['events'], true);
$revocationPositions = array_keys($GLOBALS['events'], 'revoke', true);
check(count($revocationPositions) === 2 && $revocationPositions[0] < $issue && $issue < $revocationPositions[1], 'grant issued during service-save gap is followed by second revocation');
check(!isset($GLOBALS['proxmox_custom_edited_service'][101]), 'post-edit clears per-request captured old tuple');
$GLOBALS['stateHooks']['ServiceEdit'](['serviceid' => 101]);
check(count($GLOBALS['revocations']) === 2, 'post-edit without captured old tuple is a no-op');
resetState();
$GLOBALS['stateHooks']['PreServiceEdit'](['serviceid' => 103]);
check($GLOBALS['revocations'] === [], 'editing another module does not revoke console services');
putenv('CONSOLE_PUBLIC_ORIGIN');
echo $checks . ' checks, ' . count($failures) . " failures\n";
exit($failures ? 1 : 0);
}
