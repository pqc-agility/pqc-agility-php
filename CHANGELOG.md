# Changelog

Changes that matter to applications using this package. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/); versions follow
[Semantic Versioning](https://semver.org/). Before 1.0, a beta may change behaviour: each entry
says what to check when you update. Changes in the Rust core itself are in its
[changelog](https://github.com/pqc-agility/pqc-agility-rust/blob/main/CHANGELOG.md).

## [Unreleased]

## [0.1.0-beta.9] - 2026-12-28

### Changed (from the Rust core)
- **Public key fingerprints:** `publicKeys` gives each key's `fingerprint` (SHA-256, 64 lowercase hex
  characters); `importCounterpartyKeys` checks a key against a `fingerprint` given with it and refuses a mismatch
  with `fingerprint_mismatch`.
- **Clearer store errors:** a database failure inside a cryptographic operation names the
  application table and the SQLSTATE, for example `table wire_replay_guard in the application
  schema: undefined table (SQLSTATE 42P01)`. Cryptographic failures still give only their reason.
- **Versions as digit strings:** `key_version` and `row_version` may be given as a string of
  digits (`"7"`), as database drivers return `bigint` columns (PDO returns them as strings); anything else is still refused.

### Fixed
- **A web server that does not preload the package now gets the right error.** With PHP's default
  `ffi.enable=preload`, FFI works only on the command line and in preloaded files; the package
  reported this as "the installed native library has C ABI 1 … run vendor/bin/pqca-install", which
  could not help. It now says that FFI is limited to preloaded files and how to preload the package
  (reason `unsupported`, as before). A library that cannot be loaded at all is `library_not_found`.
  Nothing to change in working applications.

## [0.1.0-beta.8] - 2026-12-27

### Changed
- **Requests the package refuses before a call follow the C ABI contract** (interface contracts,
  Section 4.6), with the same reasons and messages as every other language package:
  - an operation name not in the library's list, even one containing a NUL character, is
    `unsupported` (a NUL name was `invalid_request`);
  - NaN, infinity, text that is not UTF-8, resources, closures and other objects with no JSON
    form are `invalid_request`, "a value in the request has no JSON form";
  - more than 127 nested arrays or objects are `invalid_request`, "the request is nested more than
    127 levels".

  **Check:** code that compared error messages; compare `reason` instead.
- The package no longer needs the mbstring extension for any check.

### Added
- Tests run the shared suite `binding-requests-v1` from the specification.

## [0.1.0-beta.7] - 2026-12-26

### Changed
- The Rust core and native library at 0.1.0-beta.7: requests refuse fields their operation does
  not read, and `decryption_key_missing` (see the core's changelog).

## [0.1.0-beta.6] - 2026-12-25

### Added
- `Provisioning::listActions` and `setActionState`: transition actions without SQL.
- `Engine::countSubjectValues`: Mode C values by format, before `accept_v1` is turned off.
- Tested with AMPHP (Revolt event loop): Core on the loop, Engine in amphp/parallel workers.

## [0.1.0-beta.5] - 2026-12-24

### Changed
- **C ABI 2:** needs the native library 0.1.0-beta.5 or later; each handle's operations are asked
  from the library, and a missing one is `unsupported`.

### Added
- Signed audit checkpoints: `writeCheckpoint`, `checkpoints`, `verifyAuditChainWith`,
  `generateCheckpointKey`.
- Erasure and key rotation; example programs.

## [0.1.0-beta.3] - 2026-12-21

### Fixed
- Memory growth in long-running workers (Workerman, Swoole, FrankenPHP).

### Added
- Alpine Linux: the installer and tests. Tested behind nginx with PHP-FPM.

## [0.1.0-beta.2] - 2026-12-21

First release on Packagist.

[Unreleased]: https://github.com/pqc-agility/pqc-agility-php/compare/v0.1.0-beta.9...HEAD
[0.1.0-beta.9]: https://github.com/pqc-agility/pqc-agility-php/compare/v0.1.0-beta.8...v0.1.0-beta.9
[0.1.0-beta.8]: https://github.com/pqc-agility/pqc-agility-php/compare/v0.1.0-beta.7...v0.1.0-beta.8
[0.1.0-beta.7]: https://github.com/pqc-agility/pqc-agility-php/compare/v0.1.0-beta.6...v0.1.0-beta.7
[0.1.0-beta.6]: https://github.com/pqc-agility/pqc-agility-php/compare/v0.1.0-beta.5...v0.1.0-beta.6
[0.1.0-beta.5]: https://github.com/pqc-agility/pqc-agility-php/compare/v0.1.0-beta.4...v0.1.0-beta.5
[0.1.0-beta.3]: https://github.com/pqc-agility/pqc-agility-php/compare/v0.1.0-beta.2...v0.1.0-beta.3
[0.1.0-beta.2]: https://github.com/pqc-agility/pqc-agility-php/releases/tag/v0.1.0-beta.2
