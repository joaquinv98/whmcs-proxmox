# Proxmox provisioning for WHMCS

**1.4.0 — security, lifecycle and WHMCS 9 compatibility update.** Based on v1.3.0.

The module provisions QEMU VPSs from templates, reserves MAC/IP identities, applies firewall/resource limits and exposes start/stop/reboot/reinstall through WHMCS. Its optional standalone gateway supplies noVNC without disclosing a Proxmox account password, API token or general PVE session.

Read [INSTALL.md](INSTALL.md), [SECURITY.md](SECURITY.md) and [LIFECYCLE.md](LIFECYCLE.md) before activation. The [console gateway](console-gateway/README.md) needs a separately deployed service and HTTPS origin.

## Changes

- Verified TLS, bounded timeouts, strict HTTP/JSON handling; no request-body/credential/exception-trace logging.
- Client POST/session nonce, account ownership and delegated permissions enforced on the server.
- Per-service MySQL locks, serialized network reservations, durable clone ownership/recovery and exact disk targets. Required firewall errors prevent startup.
- Administrator-only VM routing fields; customer custom fields cannot override placement, security policy or paid resources.
- Configurable CPU, RAM and disk minima per OS template; delivery thresholds are chosen by the operator.
- WHMCS 9 cart option handling, OS minimum messages in the selected client language, and optional hiding of unused nameserver fields.
- Repeated module loads preserve hooks and callbacks when WHMCS opens a service-linked support ticket.
- New clones can join a console pool automatically. No new permanent customer PVE user/password or legacy permission restoration.
- Vendored noVNC 1.6.0 and Chart.js 4.5.1; no moving CDN scripts or npm server dependencies.

## Tests

```text
php -n tests/lifecycle_test.php
php -n tests/transport_test.php
php -n tests/access_test.php
php -n tests/state_test.php
php -n tests/hook_test.php
php -n tests/bootstrap_test.php hooks-first
php -n tests/bootstrap_test.php module-first
php -n tests/bootstrap_test.php repeated-module
```

These tests execute actual source with mocked WHMCS/PVE I/O or real file includes without WHMCS initialization. Some PHP builds require `-d extension=ctype -d extension=tokenizer` with `-n`. In `console-gateway`, run `node --test` using Node.js 24 and OpenSSL to generate temporary localhost TLS fixtures. See [test boundaries](tests/README.md); unit tests do not establish deployment compatibility.

Runtime files: `proxmox_custom.php`, `api.php`, `access.php`, `lifecycle.php`, `hooks.php`, root `clientarea.tpl`, `assets/`. `schema.sql` is an explicit activation migration. Keep SQL, tests, gateway service files, reports and backups outside the public document root.

Existing VPSs are not automatically resized. This module has no `ChangePackage` implementation: validating an upgrade does not itself resize a running guest. OS changes during a resource upgrade are rejected; an explicit reinstall is required.
