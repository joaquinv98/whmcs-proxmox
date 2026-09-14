# Test boundaries

PHP tests execute actual source with fake authentication, Capsule/PDO and PVE I/O, or real includes without WHMCS initialization. Run with cURL disabled (`-n`). Some PHP builds require `-d extension=ctype -d extension=tokenizer` after `-n`.

- `lifecycle_test.php`: resource units/minima, exact disk targets, clone ownership/retry, required firewall setup, complete inventory, reservations and cart decoding.
- `transport_test.php`: TLS, redirects, deadlines, malformed URL/path/JSON handling and credential redaction.
- `access_test.php`: POST/CSRF/account/delegate/status checks, grant signatures and console revocation.
- `state_test.php`: routing fields, ownership, locking, action ordering, pending reinstall and service-transfer revocation.
- `hook_test.php`: WHMCS 9 cart fields, OS minima, localized messages and optional nameserver visibility.
- `bootstrap_test.php`: real file loading in fresh processes; run separately with `hooks-first`, `module-first` and `repeated-module`. The original unguarded entrypoint fails these scenarios.

For the gateway, install Node.js 24 and OpenSSL, then run `node --test` in `console-gateway`. Set `OPENSSL_BIN` if the executable is outside PATH. Tests generate temporary localhost TLS credentials and immediately remove the files; fake PVE servers bind only to loopback. Vendored source hashes are checked against pinned manifests.

These suites do not validate a licensed WHMCS checkout/theme installation, live PVE ACLs, billing changes, packet isolation or guest workloads. Test those separately with a disposable service before activation. Keep environment-specific reports, backups and credentials outside release source and web roots.
