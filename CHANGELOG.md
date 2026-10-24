# Changelog

## Unreleased

- Start at boot follows the WHMCS service status: Create, Reinstall and Unsuspend set `onboot=1` once the VM is fully protected and running, Suspend sets `onboot=0` as its last step. An active service powered off by its owner still starts with its node; a suspended one stays off after a node reboot. Suspend and Unsuspend skip the stop/start when the VM is already in the target state, so queued retries complete.

## 1.4.0-rc1

Security, lifecycle and WHMCS 9 compatibility changes based on v1.3.0.

- Centralized verified HTTPS transport, bounded task waits and strict API failures.
- POST/CSRF/account/permission checks, trusted resource settings and administrator-only VM routing.
- Service/allocation/field-definition locks, durable ownership markers, exact disk sizing and recoverable partial clones; preserved ownership while reinstall deletion is pending.
- Fail-closed required firewall/IP-filter/isolation setup and inherited audit checks before MAC allocation.
- Configurable OS minima and cart validation; Windows example uses 2 cores/3072MB/20GB.
- Separate console-only gateway with one-use 60-second grants, per-connection cookies, 15-minute active expiry and revocation; pool membership for new clones.
- Retired customer PVE password/login helper and user recreation, removed unused unsafe async code.
- Vendored noVNC/Chart.js, offline regressions, migration/security/rollback documentation.

- WHMCS 9 singular cart fields, localized minimum-resource messages and optional Standard Cart nameserver integration.
- Guarded module declarations prevent fatal errors when hooks and service pages load the entrypoint more than once.
- Gateway tests generate temporary localhost TLS credentials instead of distributing a static private key.

## 1.3.0 baseline

Per-VM firewall setup, automatic IP filters and optional isolation groups.
