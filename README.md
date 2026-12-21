# PQC Agility for PHP

Post-quantum cryptographic agility for application data in PHP: protect database fields, log fields, files, and messages between organizations with algorithms chosen by policy, not by code, so a deployment moves between algorithms without rewriting the application or its data.

This package implements the [PQC Agility specification](https://github.com/pqc-agility/spec) (Blueprint v8.2). Its cryptography and I/O come from the Rust core, [`pqc-agility-rust`](https://github.com/pqc-agility/pqc-agility-rust), through its C interface and PHP's FFI extension.

**Status:** early development. Not yet on Packagist, and the native library is not bundled yet: build it from source as shown below.

## Example

```php
use PqcAgility\Engine;

$engine = new Engine($config);
$stored = $engine->protectField('customers', 'email', [$rowId], 'alice@example.com', $orgId);
$email = $engine->openField('customers', 'email', [$rowId], $stored);
```

`$config` is a deployment configuration ([schema](https://github.com/pqc-agility/spec/blob/main/interfaces/schemas/deployment-config-v1.schema.json), [examples](https://github.com/pqc-agility/spec/tree/main/interfaces/examples/deployment)). Passwords and tokens come from the environment, never from the configuration.

## Classes

| Class | Use |
| :--- | :--- |
| `Engine` | The running service: fields, blind-index search, data-subject fields, messages to partners. The library reads keys and policies itself. |
| `Provisioning` | Key versions, field and channel policies, partners, policy evaluation, audit-chain check, and the live CBOM (`exportCbom()`) |
| `Core` | The same formats with keys you supply: no database, network, or file access |

Failures throw `PqcaException`, with a stable `reason` code and no secrets.

## Requirements

- PHP 8.3 or later, 64-bit, with the `ffi` and `json` extensions.
- The native library. Set `PQCA_LIBRARY` to its absolute path, or place it in this package's `lib` folder.

### Web servers

By default PHP allows FFI only on the command line and in preloaded files (`ffi.enable=preload`). Keep that setting and preload this package, so that no other code in the application can use FFI:

```ini
opcache.preload=/path/to/vendor/pqc-agility/pqc-agility/preload.php
opcache.preload_user=www-data
```

PHP does not support preloading on Windows.

### Handles and processes

Create handles in the request or worker that uses them. A handle cannot be used after `fork()`, cloned, or serialized. Each handle has its own database connections and caches, so a long-running worker can keep one open. Under PHP-FPM each request opens its own.

## Build and test

```bash
git clone --recurse-submodules https://github.com/pqc-agility/pqc-agility-php.git
cd pqc-agility-php
cargo build --locked --manifest-path rust/Cargo.toml -p pqc-agility-ffi
composer install
PQCA_LIBRARY="$PWD/rust/target/debug/libpqc_agility.so" vendor/bin/phpunit
```

Tests that need PostgreSQL are skipped unless `PQCA_TEST_PG_HOST` and `PQCA_TEST_PG_PORT` are set; CI runs them.

## Security

See [SECURITY.md](SECURITY.md). Licence: Apache-2.0.
