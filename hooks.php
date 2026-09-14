<?php
if (!defined('WHMCS')) { die('This file cannot be accessed directly'); }
require_once __DIR__ . '/proxmox_custom.php';
use WHMCS\Database\Capsule;

add_hook('ClientAreaPageCart', 1, function ($vars) {
    if (($vars['templatefile'] ?? '') !== 'configureproduct') { return []; }
    $product = Capsule::table('tblproducts')->where('id', (int) ($vars['productinfo']['pid'] ?? 0))->first();
    // Standard Cart's optional integration hides DNS prefixes unused by this module.
    return ['proxmoxHideNameServers' => $product && $product->servertype === 'proxmox_custom'];
});

function proxmox_custom_cartResourceParams($productId, array $item)
{
    $product = Capsule::table('tblproducts')->where('id', (int) $productId)->first();
    if (!$product || $product->servertype !== 'proxmox_custom') { return null; }
    $params = (array) $product;
    $params['configoptions'] = [];
    $params['customfields'] = [];
    $options = Capsule::table('tblproductconfigoptions as o')
        ->join('tblproductconfiglinks as l', 'l.gid', '=', 'o.gid')->where('l.pid', (int) $productId)->select('o.*')->get();
    foreach ($options as $option) {
        $name = explode('|', $option->optionname, 2)[0];
        if (!in_array($name, ['CPUCores', 'RAM', 'DiskSize', 'NetworkSpeed', 'TemplateID'], true)) { continue; }
        if (!array_key_exists($option->id, $item['configoptions'] ?? [])) {
            throw new Exception('Select all CPU, RAM, disk, network and OS options before checkout.');
        }
        $selected = $item['configoptions'][$option->id];
        if (in_array((int) $option->optiontype, [1, 2], true)) {
            $sub = Capsule::table('tblproductconfigoptionssub')->where('configid', $option->id)->where('id', (int) $selected)->first();
            if (!$sub) { throw new Exception('Invalid selected resource option.'); }
            $selected = explode('|', $sub->optionname, 2)[0];
        }
        $params['configoptions'][$name] = $selected;
    }
    foreach (Capsule::table('tblcustomfields')->where('type', 'product')->where('relid', (int) $productId)->get() as $field) {
        if (array_key_exists($field->id, $item['customfields'] ?? [])) {
            $params['customfields'][$field->fieldname] = $item['customfields'][$field->id];
        }
    }
    return $params;
}

function proxmox_custom_validateCartItem(array $item)
{
    try {
        $params = proxmox_custom_cartResourceParams($item['pid'] ?? 0, $item);
        if ($params !== null) { proxmox_custom_validateResources($params); }
        return [];
    } catch (Throwable $e) { return ['VPS: ' . $e->getMessage()]; }
}

add_hook('ShoppingCartValidateProductUpdate', 1, function ($vars) {
    $index = $vars['i'] ?? null;
    $item = $index !== null ? ($_SESSION['cart']['products'][$index] ?? []) : [];
    if (!$item) { return []; }
    foreach (['configoption' => 'configoptions', 'customfield' => 'customfields'] as $request => $field) {
        // Standard Cart posts singular names; plural names are the stored cart format.
        $source = array_key_exists($request, $vars) ? $request : $field;
        if (array_key_exists($source, $vars)) {
            if (!is_array($vars[$source])) { return ['VPS: Invalid product option fields.']; }
            $item[$field] = $vars[$source];
        }
    }
    return proxmox_custom_validateCartItem($item);
});

add_hook('ShoppingCartValidateCheckout', 1, function ($vars) {
    $errors = [];
    foreach (($_SESSION['cart']['products'] ?? []) as $item) { $errors = array_merge($errors, proxmox_custom_validateCartItem($item)); }
    return array_values(array_unique($errors));
});

// WHMCS documents service id + target pid here; selected option IDs are request data.
function proxmox_custom_validateUpgradeResources(array $vars)
{
    try {
        $service = Capsule::table('tblhosting')->where('id', (int) ($vars['id'] ?? 0))->first();
        if (!$service) { return []; }
        $productId = (int) ($vars['pid'] ?? 0);
        if ($productId <= 0) { $productId = (int) $service->packageid; }
        $currentItem = ['pid' => (int) $service->packageid, 'configoptions' => [], 'customfields' => []];
        foreach (Capsule::table('tblhostingconfigoptions')->where('relid', $service->id)->get() as $selection) {
            $option = Capsule::table('tblproductconfigoptions')->where('id', $selection->configid)->first();
            if ($option) { $currentItem['configoptions'][$selection->configid] = in_array((int) $option->optiontype, [1, 2], true) ? $selection->optionid : $selection->qty; }
        }
        $currentParams = proxmox_custom_cartResourceParams($currentItem['pid'], $currentItem);
        $item = $currentItem;
        $item['pid'] = $productId;
        $requested = $vars['configoptions'] ?? ($_POST['configoption'] ?? ($_POST['configoptions'] ?? []));
        if (is_array($requested)) { $item['configoptions'] = array_replace($item['configoptions'], $requested); }
        $targetParams = proxmox_custom_cartResourceParams($productId, $item);
        if ($targetParams === null) { return []; }
        if ($currentParams !== null && (int) proxmox_custom_GetOption($targetParams, 'TemplateID', 100)
            !== (int) proxmox_custom_GetOption($currentParams, 'TemplateID', 100)) {
            return ['VPS: changing the operating system requires an explicit reinstall; it cannot be combined with a resource upgrade.'];
        }
        proxmox_custom_validateResources($targetParams);
        return [];
    } catch (Throwable $e) { return ['VPS: resource validation failed. ' . $e->getMessage()]; }
}

add_hook('ShoppingCartValidateUpgrade', 1, function ($vars) {
    return proxmox_custom_validateUpgradeResources($vars);
});

// Revoke the old owner/server's sessions before an administrator saves a service edit.
add_hook('PreServiceEdit', 1, function ($vars) {
    $service = Capsule::table('tblhosting')->where('id', (int) ($vars['serviceid'] ?? 0))->first();
    if (!$service) { return; }
    $product = Capsule::table('tblproducts')->where('id', (int) $service->packageid)->first();
    if (!$product || $product->servertype !== 'proxmox_custom') { return; }
    $GLOBALS['proxmox_custom_edited_service'][$service->id] = (int) $service->server;
    proxmox_custom_withLock('service:' . (int) $service->id, function () use ($service) {
        proxmox_custom_revokeConsoleSessions(['serviceid' => (int) $service->id, 'serverid' => (int) $service->server]);
    });
});

// Close any launch minted between the pre-save hook and WHMCS's database update.
add_hook('ServiceEdit', 1, function ($vars) {
    $serviceId = (int) ($vars['serviceid'] ?? 0);
    $oldServer = $GLOBALS['proxmox_custom_edited_service'][$serviceId] ?? null;
    if ($oldServer === null) { return; }
    unset($GLOBALS['proxmox_custom_edited_service'][$serviceId]);
    proxmox_custom_withLock('service:' . $serviceId, function () use ($serviceId, $oldServer) {
        proxmox_custom_revokeConsoleSessions(['serviceid' => $serviceId, 'serverid' => $oldServer]);
    });
});
