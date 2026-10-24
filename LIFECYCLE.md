# Lifecycle hardening

This hardens create/reinstall and service actions. It does not resize or change existing VMs automatically.

## Activation

1. Apply `schema.sql` to the WHMCS database before activating this module version. It creates durable state and marks routing/cooldown fields administrator-only. The runtime only checks table presence; it never performs DDL. Back up the database first.
2. Deploy `lifecycle.php` and `hooks.php` alongside `proxmox_custom.php` and the shared `api.php` provided by the main integration. Re-save the product Module Settings so WHMCS detects the new module hooks.
3. Append-only module option 10 is `OSMinimumPolicy`. For example, `{"100":{"cpu":2,"ramMB":3072,"diskGB":20}}` sets delivery minima for illustrative template ID `100`; replace the ID and thresholds with your own policy. Empty explicitly disables extra OS policy; the template's real scsi0 size is always enforced before clone/delete. Existing VMs are untouched. Configure other template IDs in the same object as needed.

Module RAM values are MB and network values are Mbps. Paid configurable overrides retain GB for RAM and MB/s for network. Product/custom fields must not override security policy; the main integration's trusted GetOption handles that restriction.

The installed hook validates product update, final checkout and upgrade requests using the same minimum resource validator. It does not reserve a network or call PVE during checkout. Selected numeric option IDs are resolved against the product's configured option group. Product upgrades with different option groups require valid target selections and fail closed if absent. Verify both configurable-option upgrades and package upgrades on the deployed WHMCS version/order-form theme before release. Official hook contracts: https://developers.whmcs.com/hooks-reference/shopping-cart/ and hook activation: https://developers.whmcs.com/hooks/module-hooks/ .

## Start at boot

The module owns the VM `onboot` flag and derives it from the WHMCS service status, never from the current power state: Create, Reinstall and Unsuspend set it to 1, Suspend sets it to 0, Terminate removes the VM. Create sets it only after the firewall, IP filter, isolation and rate limit are applied and the VM has started, so a failed or partial provision never boots with its node. Suspend clears it as its last step, so a failed suspension leaves the still-active service with start at boot. Templates do not need `onboot`; a template value is overwritten when the clone is configured. Services provisioned by earlier versions keep the template value until their next Create, Reinstall, Suspend or Unsuspend.

## Failure and recovery

Each service action holds a MySQL advisory lock; allocation also uses one database-wide pool lock, with a 10-second bounded wait. Selection, inventory, and persistence of the MAC/IP reservation are covered by the pool lock. This deliberately serializes allocations across overlapping server pools; at much larger scale use explicit unique network reservation constraints with a pool model. MySQL connection loss releases its advisory locks, so do not introduce automatic DB reconnect during an active operation.

Before clone/delete, the module validates resource policy, actual template scsi0 size, complete cluster MAC inventory, reserved IP/MAC, pool identity, bridge and configured security group. Missing/malformed pool public IPs fail closed, including legacy MAC-only pool lines. Supplied private IP anti-spoofing, firewall options and requested isolation failures prevent start. Manual Start/Reboot/Unsuspend also block incomplete provisioning.

The allocator first verifies inherited `VM.Audit` on `/vms`, because PVE can silently filter inaccessible VMs from an otherwise successful inventory. A provisioning token with per-VM mutation ACLs alone can lose those ACLs when the VM is deleted; use reviewed pool-scoped allocation/mutation rights to support reinstall without granting global VM mutation.

An attempt records a random durable marker before cloning and passes the same marker in the clone request's description. Retry resumes an existing VM only if its description exactly matches that attempt, its server/template match, and it has no PVE task lock. Clone timeout can therefore recover without adopting another VM. No failure path deletes a VM as rollback. Unknown clone outcomes with no visible VM require operator review, as do changed/missing markers. Keep descriptions intact for pending attempts. Complete attempts are idempotent and do not reconfigure/restart the VM.

Durable network reservations are retained on provisioning failure for a verified retry. For a cancelled/abandoned attempt, an administrator must establish the clone outcome and ownership before clearing its record/reservation; do not clear records while a PVE task might still be running. Successful Terminate releases the module reservation. Reinstall preserves it and records the cooldown before deletion. This implementation never automatically deletes a shared legacy PVE user, never creates a new permanent customer PVE user and never regrants legacy ACLs on Unsuspend. Session revocation is integrated by the main access layer.

While reinstall deletion is pending, `previous_description` retains the original VM's ownership proof and stage `reinstall-pending` blocks manual startup/adoption as a new clone. Confirmed deletion changes stage to `reserved` and clears the old description. A failed deletion can be resumed through explicit reinstall after cooldown or explicit termination; a crash with an uncertain/missing VM still requires operator review.

## Offline regression check

Run `php -n tests/lifecycle_test.php`. It extracts actual functions from the module and uses mocked I/O; it does not connect to WHMCS or Proxmox. It covers resource units, policy rejection, template disk floor, exact growth/no-growth, disk/config/firewall/isolation failures, retry ownership, clone response timeout, reinstall preflight, incomplete inventory, interleaved allocator attempts, finally lock release and cart option decoding. Real PVE and WHMCS integration testing remains necessary; mocks do not demonstrate MySQL locking across hosts or actual hook activation.
