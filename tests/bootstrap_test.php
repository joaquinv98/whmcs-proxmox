<?php
// Run each mode in a fresh PHP process with -n. No WHMCS bootstrap or I/O mocks:
// loading these real files must only declare functions and register hooks.
define('WHMCS', true);
$hooks = [];
function add_hook($name, $priority, $callback) {
    $GLOBALS['hooks'][$name][] = $callback;
}

$repo = dirname(__DIR__);
$mode = $argv[1] ?? '';
switch ($mode) {
    case 'hooks-first':
        require $repo . '/hooks.php';
        break;
    case 'module-first':
        require $repo . '/proxmox_custom.php';
        require $repo . '/hooks.php';
        break;
    case 'repeated-module':
        require $repo . '/proxmox_custom.php';
        include $repo . '/proxmox_custom.php';
        require $repo . '/hooks.php';
        break;
    default:
        fwrite(STDERR, "Usage: php -n tests/bootstrap_test.php hooks-first|module-first|repeated-module\n");
        exit(64);
}

$metadata = proxmox_custom_MetaData();
$options = proxmox_custom_ConfigOptions();
$registered = $hooks;
include $repo . '/proxmox_custom.php';
include $repo . '/proxmox_custom.php';
if (proxmox_custom_MetaData() !== $metadata || $metadata['APIVersion'] !== '1.1'
    || proxmox_custom_ConfigOptions() !== $options || $hooks !== $registered) {
    throw new RuntimeException('Repeated module load changed callbacks or configuration.');
}
foreach (['ShoppingCartValidateProductUpdate', 'ShoppingCartValidateCheckout',
    'ShoppingCartValidateUpgrade', 'PreServiceEdit', 'ServiceEdit'] as $name) {
    if (count($hooks[$name] ?? []) !== 1 || !is_callable($hooks[$name][0])) {
        throw new RuntimeException('Missing or duplicate hook: ' . $name);
    }
}
foreach (['GetOption', 'validateResources', 'validateCartItem', 'validateUpgradeResources',
    'withLock', 'revokeConsoleSessions', 'ClientArea', 'CreateAccount', 'writeServiceField'] as $name) {
    if (!function_exists('proxmox_custom_' . $name)) {
        throw new RuntimeException('Missing module dependency: ' . $name);
    }
}
echo "PASS {$mode}: real includes preserve module functions and " . count($hooks) . " hooks\n";
