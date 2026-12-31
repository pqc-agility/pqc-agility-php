# Security Policy

## Supported versions

Fixes, security fixes included, go into the next release; older betas get no fix releases. A security advisory names the affected versions and the version that fixes the problem, and advises upgrading. See [stability and versioning](https://github.com/pqc-agility/spec/blob/main/docs/stability-and-versioning.md).

## Reporting a vulnerability

Report vulnerabilities privately through GitHub: open the repository's **Security** tab and choose
**Report a vulnerability**. Do not open a public issue, pull request, or discussion for a suspected
vulnerability. Include the affected function, the commit, the impact, and steps or a minimal test
that reproduces it. Reports are acknowledged as soon as possible, normally within seven days.

Issues in the Rust core or the C ABI belong to
[`pqc-agility-rust`](https://github.com/pqc-agility/pqc-agility-rust/security); a report sent here
is forwarded.

## Scope

In scope: the PHP package (`src`): handling of plaintext and key material on the PHP side, the FFI
declarations, configuration and error handling, and anything that lets a caller bypass a check the
C interface performs.

Out of scope: test material (fixed test passwords, the development secret store), and deployments
that disable documented safeguards.

## Security practices

* The package loads one native library through FFI, only from an absolute path; the declarations
  are compared with the C header in CI.
* `pqca-install` unpacks an archive only if its SHA-256 is the one in this package. Those values are
  set after verifying the archives' signed build provenance (`tools/update-native.sh`).
* It works with PHP's default `ffi.enable=preload`, so the rest of an application need not be
  allowed to use FFI.
* Arguments that carry plaintext or keys are marked `#[\SensitiveParameter]`, so PHP leaves them out
  of stack traces.
* Development dependencies are locked to versions at least two weeks old. There are no runtime
  dependencies besides PHP and its extensions.
* PHP cannot reliably wipe strings: opened plaintext is returned as a string, so keep its lifetime
  short. The library wipes its own copies, including parsed requests.
