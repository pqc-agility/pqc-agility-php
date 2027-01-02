# PQC Agility for PHP

Post-quantum cryptographic agility for application data in PHP: protect database fields, log fields, files, and messages between organizations with algorithms chosen by policy, not by code, so a deployment moves between algorithms without rewriting the application or its data.

This package implements the [PQC Agility specification](https://github.com/pqc-agility/spec) (Blueprint v8.2). Its cryptography and I/O come from the Rust core, [`pqc-agility-rust`](https://github.com/pqc-agility/pqc-agility-rust), through its C interface and PHP's FFI extension.

**Status:** a pre-release for evaluation. APIs may change before 1.0; byte formats stay readable
([stability and versioning](https://github.com/pqc-agility/spec/blob/main/docs/stability-and-versioning.md)).

## Install

```bash
composer require pqc-agility/pqc-agility:^0.2@beta
vendor/bin/pqca-install
```

The second command downloads the native library for your platform from the [signed release](https://github.com/pqc-agility/pqc-agility-rust/releases) of the Rust core, and checks its SHA-256 against the value in this package. Composer does not run commands of a dependency by itself, and removes the library when it updates the package. So add this to your application's `composer.json`:

```json
"scripts": {
    "post-install-cmd": "pqca-install",
    "post-update-cmd": "pqca-install"
}
```

Without internet access, or behind a proxy: `vendor/bin/pqca-install --url` prints the address and SHA-256, and `--from <file>` installs the downloaded file.

## Example

```php
use PqcAgility\Engine;

$engine = new Engine($config);
$stored = $engine->protectField('customers', 'email', [$rowId], 'alice@example.com', $orgId);
$email = $engine->openField('customers', 'email', [$rowId], $stored);
```

`$config` is a deployment configuration ([schema](https://github.com/pqc-agility/spec/blob/main/interfaces/schemas/deployment-config-v1.schema.json), [examples](https://github.com/pqc-agility/spec/tree/main/interfaces/examples/deployment)). Passwords and tokens come from the environment, never from the configuration.

Complete programs are in [`examples/`](examples/), run in CI against PostgreSQL 19 over TLS and shown in the [guides](https://pqcagility.dev/docs/guides/): `fields` (setup, protect, search, open), `envelope` (the public-key envelope), `erasure` (retention rules, a legal hold, and the scheduled job), `rotation` (a rotation job with a second person's approval, checks, and cutover; it writes its rows with PDO, so it needs `pdo_pgsql`), `messages` (two organizations), `cbom` (the live CBOM), `files` and `core` (no database). Each part connects as its own database user. To run them on your computer, with Docker or nerdctl, after `composer install` and `vendor/bin/pqca-install`:

```sh
examples/run.sh                        # every example
RUNTIME=nerdctl examples/run.sh messages
```

The package needs a native library with C ABI 2 (0.1.0-beta.5 or later), or one built from the pinned Rust core (`rust/`) and named in `PQCA_LIBRARY`; it refuses an older library with reason `unsupported`. A method whose operation the loaded library lacks fails with reason `unsupported`.

## Classes

| Class | Use |
| :--- | :--- |
| `Engine` | The running service: fields, blind-index search, data-subject fields, messages to partners, rotation batches. The library reads keys and policies itself. |
| `Provisioning` | Key versions, field and channel policies, partners, policy evaluation, audit-chain check, the live CBOM (`exportCbom()`), and rotation jobs |
| `Erasure` | Retention rules, legal holds, erasure requests, and the scheduled job, as the erasure operator's database user |
| `Core` | The same formats with keys you supply: no database, network, or file access |

Failures throw `PqcaException`, with a stable `reason` code and no secrets.

`Engine` and `Core` tell which provider runs each algorithm: `providers()` (for example
`['ML-DSA-65' => 'aws-lc-rs', ...]`) and `backends()` (each registry algorithm: `core`, or `none`
where the core does not serve it). PHP runs every algorithm in the Rust core; the settings
`crypto.backend`, `crypto.provider_order` and `crypto.algorithm_backends` are checked with the
same rules and messages as in the other languages, and a setting asking for a native backend is
refused when the handle opens.

## Requirements

- PHP 8.3 to 8.6, 64-bit, with the `ffi`, `json` and `zlib` extensions, and `openssl` for the download.
- Linux with glibc 2.28 or later, or with musl 1.2 such as Alpine (x86-64, ARM64), macOS 11 on Apple silicon or 10.15 on Intel, or Windows (x86-64).

To use a library that you built yourself, set `PQCA_LIBRARY` to its absolute path.

### Web servers

By default PHP allows FFI only on the command line and in preloaded files (`ffi.enable=preload`). Keep that setting and preload this package, so that no other code in the application can use FFI:

```ini
opcache.preload=/path/to/vendor/pqc-agility/pqc-agility/preload.php
opcache.preload_user=www-data
```

PHP does not support preloading on Windows.

### Handles and processes

Create handles in the request or worker that uses them. The library refuses a handle used in a child after `fork()` (reason `forked`), and closing it there leaves the parent's connections alone; a handle cannot be cloned or serialized. Each handle has its own database connections and caches, so a long-running worker (RoadRunner, FrankenPHP worker mode, Swoole, a queue consumer) should open one and keep it. Under PHP-FPM each request opens its own: that costs a database connection (with its TLS handshake) and a key lookup per request, as nothing is cached between requests. The engine's provider inventory adds no rows in either case: it keeps one row per distinct observation and refreshes its time at most hourly.

## Build and test

```bash
git clone --recurse-submodules https://github.com/pqc-agility/pqc-agility-php.git
cd pqc-agility-php
cargo build --locked --manifest-path rust/Cargo.toml -p pqc-agility-ffi
composer install
PQCA_LIBRARY="$PWD/rust/target/debug/libpqc_agility.so" vendor/bin/phpunit
```

Tests that need PostgreSQL are skipped unless `PQCA_TEST_PG_HOST` and `PQCA_TEST_PG_PORT` are set; CI runs them.

**Conformance.** This package is the PHP adapter for the C ABI ([interface contracts, Section 4.6](https://github.com/pqc-agility/spec/blob/main/interfaces/contracts.md#46-inbound-port-the-c-abi)), in three layers: loader, boundary and facades. Its tests run the spec's [`binding-requests-v1`](https://github.com/pqc-agility/spec/blob/main/conformance/bindings/binding-requests-v1.json) from the `rust` submodule, so it refuses the same requests, with the same reasons and messages, as every other language package.

## Security

See [SECURITY.md](SECURITY.md). Licence: Apache-2.0.

Built by a person with AI: see [who is behind it](https://pqcagility.dev/about/#who-is-behind-it).
